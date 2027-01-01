<?php

namespace Solt\Bonus\Tests\Feature\Import;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Solt\Bonus\Console\ImportCommand;
use Solt\Bonus\Models\Card;
use Solt\Bonus\Models\CardOperation;
use Solt\Bonus\Models\LegalEntity;
use Solt\Bonus\Models\Pharmacy;
use Solt\Bonus\Services\LedgerService;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/bonus-import-' . uniqid();
        mkdir($this->dir);
        file_put_contents($this->dir . '/legal_entities.csv',
            "inn;name\n544505317704;Калганова О.А. (ИП)\n5445108738\\544601001;ООО \"АРТ Фарм\"\n");
        file_put_contents($this->dir . '/pharmacies.csv',
            "number;name;inn\n1;01 Первомайская 12;544505317704\n39;АРТ;5445108738\n77;Нет такого ИНН;1234567890\n");
        file_put_contents($this->dir . '/cards_544505317704.csv',
            "short_code;firstname;name;lastname;birthdate;phone;city;gender;newsletter_agree;status;guid;balance\n"
            . "DISN32569;Денисова;Татьяна;Андреевна;20.01.1954;+79139465878;Бердск;1;1;0;1500000001;298.51\n"
            . "DISN40072;Маркелова;Анастасия;Юрьевна;;;Бердск;1;1;0;1500000009;6.11\n"
            . "DISN00000;Пустая;Карта;;01.01.1990;+79000000000;Бердск;0;0;0;1500000099;0.00\n");
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_import_creates_directories_cards_and_opening_balances()
    {
        $this->artisan('bonus:import', ['dir' => $this->dir, '--date' => '2026-11-01'])->assertExitCode(0);

        $this->assertEquals(2, LegalEntity::count());
        $this->assertNotNull(LegalEntity::where('inn', '5445108738')->first(), 'КПП отрезан');
        $this->assertEquals(2, Pharmacy::count(), 'аптека с неизвестным ИНН пропущена');

        $card = Card::where('short_code', 'DISN32569')->first();
        $this->assertEquals('Денисова', $card->name, '2-я колонка — фамилия');
        $this->assertEquals('Татьяна', $card->firstname);
        $this->assertEquals(298.51, $card->getBalance());
        $this->assertEquals(LegalEntity::where('inn', '544505317704')->value('id'), $card->fresh()->legal_entity_id);

        $op = CardOperation::where('card_id', $card->id)->first();
        $this->assertEquals(ImportCommand::OPENING_DOCUMENT_TYPE, $op->document_type);
        $this->assertEquals('2026-11-01', substr((string) $op->document_date, 0, 10));
        $this->assertNull($op->pharmacy_id);

        $noDate = Card::where('short_code', 'DISN40072')->first();
        $this->assertNull($noDate->birthdate);
        $this->assertNull($noDate->phone);

        $this->assertEquals(0, Card::where('short_code', 'DISN00000')->first()->getBalance());
        $this->assertEquals(2, CardOperation::count(), 'нулевой остаток не создаёт операцию');
    }

    public function test_import_is_idempotent()
    {
        $this->artisan('bonus:import', ['dir' => $this->dir])->assertExitCode(0);
        $this->artisan('bonus:import', ['dir' => $this->dir])->assertExitCode(0);

        $this->assertEquals(3, Card::count());
        $this->assertEquals(2, CardOperation::count());
        $card = Card::where('short_code', 'DISN32569')->first();
        $this->assertEquals(298.51, $card->getBalance());
        $this->assertSame([], LedgerService::checkCard($card->id));
    }

    /** Битая запись (перевод строки внутри кода карты, как в выгрузке 1С) пропускается, остальные грузятся. */
    public function test_broken_rows_are_skipped_and_reported()
    {
        file_put_contents($this->dir . '/cards_544505317704.csv',
            "short_code;firstname;name;lastname;birthdate;phone;city;gender;newsletter_agree;status;guid;balance;\r\n"
            . "DISN37905;Григоренко;Марина;Владимировна;25.04.1964;+79130000000;Бердск;1;0;0;1100000644;10.00;\r\n"
            . "DISN8691K\r\nD;K\r\nD;;;;;Бердск;0;0;0;1100000645;0.00;\r\n"
            . "DISN8692;;;;;;Бердск;0;0;0;1100000646;5.00;\r\n");

        $stats = app(\Solt\Bonus\Services\ImportService::class)
            ->import($this->dir . '/legal_entities.csv', $this->dir . '/pharmacies.csv', ['544505317704' => $this->dir . '/cards_544505317704.csv'], '2026-12-31');

        $this->assertEquals(2, Card::count());
        $this->assertEquals(2, $stats['cards']);
        $this->assertEquals(5.0, Card::where('short_code', 'DISN8692')->first()->getBalance());
        $this->assertNull(Card::where('short_code', 'D')->first());
        $broken = array_values(array_filter($stats['skipped'], fn ($m) => str_contains($m, 'битая запись')));
        $this->assertCount(3, $broken);
        $this->assertStringContainsString('строка 3', $broken[0]);
    }

    /** Файл карт в папке может называться как угодно, лишь бы в имени был ИНН. */
    public function test_import_dir_accepts_1c_file_names()
    {
        rename($this->dir . '/cards_544505317704.csv', $this->dir . '/Bonusy544505317704544501001_fixed.csv');
        file_put_contents($this->dir . '/readme.csv', "a;b\n1;2\n");

        $stats = app(\Solt\Bonus\Services\ImportService::class)->importDir($this->dir, '2026-12-31');

        $this->assertEquals(3, $stats['cards']);
        $this->assertEquals(3, Card::count());
        $this->assertTrue((bool) array_filter($stats['skipped'], fn ($m) => str_contains($m, 'readme.csv')));
    }

    /** Очистка движений по дате документа и повторный ввод остатков на конец года. */
    public function test_purge_before_date_and_reimport_opening_balances()
    {
        $this->artisan('bonus:import', ['dir' => $this->dir, '--date' => '2025-11-01'])->assertExitCode(0);
        $card = Card::where('short_code', 'DISN32569')->first();
        $le = LegalEntity::where('inn', '544505317704')->first();

        // старые движения 2025 года и новые 2026-го (записаны «сегодня», важна дата документа)
        LedgerService::append($card, $le, null, CardOperation::$decreser_action, -50, ['document_date' => '2025-12-20', 'document_number' => 'A1', 'document_type' => 'Чек']);
        $old = LedgerService::append($card, $le, null, CardOperation::$decreser_action, -10, ['document_date' => '2025-12-30', 'document_number' => 'A2', 'document_type' => 'Чек']);
        // сторно внутри старого периода (родитель и сторно удаляются вместе, порядок важен для внешнего ключа)
        $old0 = LedgerService::append($card, $le, null, CardOperation::$decreser_action, -7, ['document_date' => '2025-12-21', 'document_number' => 'A0', 'document_type' => 'Чек']);
        LedgerService::append($card, $le, null, CardOperation::$cancel_action, 7, ['document_date' => '2025-12-22', 'document_number' => 'A0', 'document_type' => 'Сторно'], $old0);
        $new = LedgerService::append($card, $le, null, CardOperation::$increase_action, 20, ['document_date' => '2026-01-03', 'document_number' => 'B1', 'document_type' => 'Чек']);
        // сторно декабрьского чека, сделанное в январе — уходит вместе с ним
        LedgerService::append($card, $le, null, CardOperation::$cancel_action, 10, ['document_date' => '2026-01-04', 'document_number' => 'A2', 'document_type' => 'Сторно'], $old);
        $this->assertEquals(268.51, $card->getBalance());

        $this->artisan('bonus:purge-before', ['date' => '2026-01-01', '--force' => true])->assertExitCode(0);

        $this->assertEquals(1, CardOperation::count(), 'остался только январский чек');
        $this->assertEquals(20, $card->getBalance());
        $this->assertEquals(20, (float) $new->fresh()->card_after, 'остаток пересчитан');
        $this->assertEquals(0, CardOperation::where('card_id', Card::where('short_code', 'DISN40072')->value('id'))->count());

        // ввод остатков на 31.12.2025 — встаёт перед январскими операциями, они пересчитываются
        $this->artisan('bonus:import', ['dir' => $this->dir, '--date' => '2025-12-31'])->assertExitCode(0);
        $this->assertEquals(2, CardOperation::where('card_id', $card->id)->count());
        $this->assertEquals(318.51, $card->fresh()->getBalance());
        $this->assertEquals(318.51, (float) $new->fresh()->card_after);
        $this->assertSame([], LedgerService::checkCard($card->id));
        $this->assertEquals(6.11, Card::where('short_code', 'DISN40072')->first()->getBalance());

        // повтор импорта остаток не задваивает
        $this->artisan('bonus:import', ['dir' => $this->dir, '--date' => '2025-12-31'])->assertExitCode(0);
        $this->assertEquals(318.51, $card->fresh()->getBalance());
    }

    public function test_inn_from_filename()
    {
        $this->assertSame('5445108738', \Solt\Bonus\Services\ImportService::innFromFilename('Бонусы5445108738544501001.csv'), 'ИНН+КПП слитно');
        $this->assertSame('5445108738', \Solt\Bonus\Services\ImportService::innFromFilename('Бонусы5445108738.csv'));
        $this->assertSame('544505317704', \Solt\Bonus\Services\ImportService::innFromFilename('cards_544505317704.csv'));
        $this->assertNull(\Solt\Bonus\Services\ImportService::innFromFilename('cards.csv'));
    }

    public function test_bundled_import_files_are_consistent()
    {
        $this->artisan('bonus:import', ['dir' => dirname(__DIR__, 2) . '/fixtures/import'])->assertExitCode(0);

        $this->assertEquals(6, LegalEntity::count());
        $this->assertEquals(40, Pharmacy::count());
        $this->assertEquals(520, Card::count());
        $this->assertEquals(Card::count(), Card::distinct()->count('short_code'));

        foreach (Card::pluck('id') as $id) {
            $this->assertSame([], LedgerService::checkCard($id));
        }
    }
}
