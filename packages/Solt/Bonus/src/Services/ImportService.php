<?php

namespace Solt\Bonus\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Solt\Bonus\Models\Card;
use Solt\Bonus\Models\CardOperation;
use Solt\Bonus\Models\LegalEntity;
use Solt\Bonus\Models\Pharmacy;

/**
 * Загрузка справочников и карт с начальными остатками из CSV.
 *
 * Принимает как «наши» файлы (database/import, UTF-8, английские заголовки),
 * так и исходные выгрузки 1С (cp1251, русские заголовки, хвостовой «;»):
 *   юрлица   inn;name            | ИНН;Наименование
 *   аптеки   number;name;inn     | НомерАптеки;Наименование;ИНН
 *   карты    short_code;firstname;name;lastname;birthdate;phone;city;gender;newsletter_agree;status;guid;balance
 *            (2-я колонка — фамилия, 3-я — имя, несмотря на подписи; см. importCards)
 *
 * Остаток карты записывается первой операцией журнала — начислением от юрлица
 * с типом документа «Ввод остатков». Повторная загрузка безопасна: справочники
 * и карты обновляются, остаток вводится только картам, у которых ещё нет
 * операции «Ввод остатков» (операции после даты ввода пересчитываются от него).
 */
class ImportService
{
    public const OPENING_DOCUMENT_TYPE = 'Ввод остатков';

    /** Соответствие русских заголовков 1С нашим. */
    private const HEADERS = [
        'инн' => 'inn', 'наименование' => 'name', 'номераптеки' => 'number', 'номер' => 'number',
    ];

    /** @var array{legal_entities:int, pharmacies:int, cards:int, openings:int, skipped:string[], log:string[]} */
    public array $stats;

    /** @var array<string,string> путь => отображаемое имя */
    private array $names = [];

    /** Сколько карт записывается в одной транзакции (большие файлы грузятся частями). */
    public const CHUNK = 500;

    /** Вызывается после каждой записанной порции карт: fn(string $message). */
    public ?\Closure $progress = null;

    public function __construct()
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->stats = ['legal_entities' => 0, 'pharmacies' => 0, 'cards' => 0, 'openings' => 0, 'skipped' => [], 'log' => []];
    }

    /**
     * Загрузить папку целиком (legal_entities.csv, pharmacies.csv, cards_<ИНН>.csv).
     */
    public function importDir(string $dir, ?string $date = null): array
    {
        $dir = rtrim($dir, '/');
        // Файлы карт: cards_<ИНН>.csv, а также любые *.csv с ИНН в имени
        // (Бонусы5445108738544501001.csv, Bonusy5445108738_fixed.csv …).
        $cards = [];
        foreach (glob("{$dir}/*.{csv,CSV}", GLOB_BRACE) ?: [] as $file) {
            $base = basename($file);
            if (in_array(mb_strtolower($base), ['legal_entities.csv', 'pharmacies.csv'], true)) {
                continue;
            }
            $inn = self::innFromFilename($base);
            if ($inn === null) {
                $this->stats['skipped'][] = "{$base}: в имени файла нет ИНН — пропущен";
                continue;
            }
            $cards[$inn] = $file;
        }
        return $this->import(
            is_file("{$dir}/legal_entities.csv") ? "{$dir}/legal_entities.csv" : null,
            is_file("{$dir}/pharmacies.csv") ? "{$dir}/pharmacies.csv" : null,
            $cards,
            $date
        );
    }

    /**
     * Загрузить набор файлов в одной транзакции.
     *
     * @param array<string,string> $cardFiles  ИНН => путь к файлу карт
     * @param array<string,string> $names      путь => отображаемое имя файла (для загрузок из браузера)
     */
    public function import(?string $legalEntitiesFile, ?string $pharmaciesFile, array $cardFiles, ?string $date = null, array $names = []): array
    {
        $this->names = $names;
        $date = $date ? Carbon::parse($date)->format('Y-m-d') : now()->format('Y-m-d');

        @set_time_limit(0);
        @ignore_user_abort(true);

        DB::transaction(function () use ($legalEntitiesFile, $pharmaciesFile) {
            if ($legalEntitiesFile) {
                $this->importLegalEntities($legalEntitiesFile);
            }
            if ($pharmaciesFile) {
                $this->importPharmacies($pharmaciesFile);
            }
        });
        // Карты — порциями в отдельных транзакциях: файл на десятки тысяч строк
        // не влезает в один запрос, а повторная загрузка безопасна (идемпотентна),
        // поэтому при сбое уже записанные порции не теряются.
        foreach ($cardFiles as $inn => $file) {
            $this->importCards($file, (string) $inn, $date);
        }

        return $this->stats;
    }

    /**
     * ИНН из имени файла: cards_544505317704.csv, Бонусы544505317704.csv.
     */
    public static function innFromFilename(string $name): ?string
    {
        // Первая группа цифр: ИНН (10 или 12), либо ИНН+КПП слитно (10+9).
        if (!preg_match('/(\d{10,})/u', $name, $m)) {
            return null;
        }
        $d = $m[1];
        return match (strlen($d)) {
            10, 12 => $d,
            19     => substr($d, 0, 10),
            21     => substr($d, 0, 12),
            default => strlen($d) > 12 ? substr($d, 0, 10) : null,
        };
    }

    /**
     * Строки CSV как ассоциативные массивы. Кодировка определяется автоматически
     * (UTF-8 или cp1251), заголовки приводятся к нашим именам.
     */
    public function rows(string $file): \Generator
    {
        $h = fopen($file, 'r');
        $header = null;
        $lineNo = 0;
        while (($line = fgets($h)) !== false) {
            $lineNo++;
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            if (!mb_check_encoding($line, 'UTF-8')) {
                $line = mb_convert_encoding($line, 'UTF-8', 'Windows-1251');
            }
            $cols = array_map('trim', explode(';', $line));
            if ($header === null) {
                $header = [];
                foreach ($cols as $c) {
                    $c = trim($c, "\xEF\xBB\xBF \t");
                    $key = mb_strtolower($c);
                    $header[] = self::HEADERS[$key] ?? $key;
                }
                continue;
            }
            // Битая строка (перевод строки внутри поля, обрезанная запись):
            // колонок меньше, чем в заголовке, — такую строку нельзя разобрать.
            $need = count($header) - (end($header) === '' ? 1 : 0);
            $have = count($cols) - (end($cols) === '' && count($cols) > 1 ? 1 : 0);
            if ($have < $need) {
                $this->stats['skipped'][] = $this->displayName($file) . ", строка {$lineNo}: битая запись (" . mb_strimwidth($line, 0, 60, '…') . ") — пропущена";
                continue;
            }
            $cols = array_pad(array_slice($cols, 0, count($header)), count($header), '');
            yield array_combine($header, $cols);
        }
        fclose($h);
    }

    private function importLegalEntities(string $file): void
    {
        foreach ($this->rows($file) as $r) {
            $inn = self::cleanInn($r['inn'] ?? '');
            if ($inn === '') {
                continue;
            }
            $le = LegalEntity::withTrashed()->firstOrNew(['inn' => $inn]);
            $le->name = ($r['name'] ?? '') !== '' ? $r['name'] : $inn;
            $le->deleted_at = null;
            $le->save();
            $this->stats['legal_entities']++;
        }
    }

    private function importPharmacies(string $file): void
    {
        foreach ($this->rows($file) as $r) {
            if (($r['number'] ?? '') === '') {
                continue;
            }
            $inn = self::cleanInn($r['inn'] ?? '');
            $le = LegalEntity::where('inn', $inn)->first();
            if (!$le) {
                $this->stats['skipped'][] = "Аптека {$r['number']}: юрлицо с ИНН {$inn} не найдено — пропущена";
                continue;
            }
            $ph = Pharmacy::withTrashed()->firstOrNew(['number' => (int) $r['number']]);
            $ph->name = $r['name'] ?? '';
            $ph->legal_entity()->associate($le);
            $ph->deleted_at = null;
            $ph->save();
            $this->stats['pharmacies']++;
        }
    }

    private function importCards(string $file, string $inn, string $date): void
    {
        $le = LegalEntity::where('inn', $inn)->first();
        if (!$le) {
            $this->stats['skipped'][] = $this->displayName($file) . ": юрлицо с ИНН {$inn} не найдено — файл пропущен";
            return;
        }
        $n = 0;
        $inTx = false;
        try {
            foreach ($this->rows($file) as $r) {
                $code = $r['short_code'] ?? '';
                if ($code === '') {
                    continue;
                }
                if (!$inTx) {
                    DB::beginTransaction();
                    $inTx = true;
                }
                $this->importCard($r, $code, $file, $le, $date);
                $n++;
                if ($n % self::CHUNK === 0) {
                    DB::commit();
                    $inTx = false;
                    if ($this->progress) {
                        ($this->progress)($this->displayName($file) . ": записано карт {$n}…");
                    }
                }
            }
            if ($inTx) {
                DB::commit();
            }
        } catch (\Throwable $e) {
            if ($inTx) {
                DB::rollBack();
            }
            $done = intdiv($n, self::CHUNK) * self::CHUNK;
            throw new \RuntimeException($this->displayName($file) . ": сбой после {$done} записанных карт (повторная загрузка файла продолжит с того же места): " . $e->getMessage(), 0, $e);
        }
        $this->stats['log'][] = $this->displayName($file) . " (ИНН {$inn}): {$n} карт";
    }

    private function importCard(array $r, string $code, string $file, LegalEntity $le, string $date): void
    {
        {
            $card = Card::withTrashed()->firstOrNew(['short_code' => $code]);
            // В выгрузке 1С колонки идут Фамилия;Имя;Отчество, но подписаны
            // firstname;name;lastname. У нас (как и в API 1С) name = фамилия,
            // firstname = имя — поэтому колонки меняются местами.
            $card->name             = $r['firstname'] ?? '';
            $card->firstname        = $r['name'] ?? '';
            $card->lastname         = ($r['lastname'] ?? '') !== '' ? $r['lastname'] : null;
            $card->birthdate        = ($r['birthdate'] ?? '') !== '' ? Carbon::parse($r['birthdate'])->format('Y-m-d') : null;
            $card->phone            = ($r['phone'] ?? '') !== '' ? $r['phone'] : null;
            $card->city             = ($r['city'] ?? '') !== '' ? $r['city'] : null;
            $card->gender           = (int) ($r['gender'] ?? 0);
            $card->newsletter_agree = (int) ($r['newsletter_agree'] ?? 0);
            if (!ctype_digit((string) ($r['status'] ?? '0')) || strlen((string) $r['status']) > 3) {
                $this->stats['skipped'][] = $this->displayName($file) . ": карта {$code}: некорректный статус «{$r['status']}» — пропущена";
                return;
            }
            $card->status           = (int) ($r['status'] ?? 0);
            $card->guid             = ($r['guid'] ?? '') !== '' ? $r['guid'] : null;
            $card->deleted_at       = null;
            if ($card->legal_entity_id === null) {
                $card->legal_entity_id = $le->id;
            }
            $card->save();
            $this->stats['cards']++;

            $balance = (float) str_replace(',', '.', $r['balance'] ?? '0');
            if (abs($balance) >= 0.005 && !CardOperation::where('card_id', $card->id)->where('document_type', self::OPENING_DOCUMENT_TYPE)->exists()) {
                LedgerService::append($card, $le, null, CardOperation::$increase_action, $balance, [
                    'document_date'   => $date,
                    'document_number' => 'OPEN-' . substr($code, -7),
                    'document_type'   => self::OPENING_DOCUMENT_TYPE,
                ]);
                $this->stats['openings']++;
            }
        }
    }

    private function displayName(string $file): string
    {
        return $this->names[$file] ?? basename($file);
    }

    public static function cleanInn(string $inn): string
    {
        // «5445108738\544601001» — ИНН\КПП, нужен только ИНН
        return trim(explode('\\', str_replace('/', '\\', $inn))[0]);
    }
}
