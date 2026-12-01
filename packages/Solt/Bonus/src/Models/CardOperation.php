<?php

namespace Solt\Bonus\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Solt\Bonus\Database\Factories\CardOperationFactory;

/**
 * Строка журнала операций. Журнал — единственный источник баланса:
 * wallet_after / card_after — остаток кошелька и карты после этой строки.
 *
 * deleted_at здесь НЕ мягкое удаление, а пометка «погашена сторно»:
 * строка остаётся частью цепочки остатков и всегда читается.
 * Сама отмена — отдельная строка с action = 5 и parent_id на исходную.
 */
class CardOperation extends Model
{
    use HasFactory;

    protected $fillable = [
        'action',
        'document_date',
        'document_time',
        'document_number',
        'document_type',
        'amount',
        'offline',
        'amount_requested',
        'user_id',
        'comment',
    ];

    protected $casts = [
        'deleted_at'   => 'datetime',
        'amount'       => 'float',
        'wallet_after' => 'float',
        'card_after'   => 'float',
        'offline'      => 'boolean',
        'amount_requested' => 'float',
    ];

    static $increase_action = 0;
    static $decreser_action = 1;

    static $increase_return_action = 3;
    static $decreser_return_action = 4;

    static $move_action = 2;

    static $cancel_action = 5; // сторно: отмена операции parent_id

    /**
     * Нарастающий итог считается при вставке, если не задан явно
     * (LedgerService задаёт сам; фабрики в тестах — нет).
     */
    protected static function booted()
    {
        static::creating(function (CardOperation $operation) {
            // Суммы в журнале хранятся с точностью до копеек (2 знака после запятой).
            $operation->amount = round((float) $operation->amount, 2);
            if ($operation->card_after === null || $operation->wallet_after === null) {
                $amount = (float) $operation->amount;
                $operation->wallet_after = round(\Solt\Bonus\Services\LedgerService::walletBalance($operation->card_id, $operation->legal_entity_id) + $amount, 2);
                $operation->card_after   = round(\Solt\Bonus\Services\LedgerService::cardBalance($operation->card_id) + $amount, 2);
            } else {
                $operation->wallet_after = round((float) $operation->wallet_after, 2);
                $operation->card_after   = round((float) $operation->card_after, 2);
            }
        });

        // Строка задним числом (не через LedgerService::append, например из фабрики/импорта):
        // остатки более поздних строк карты пересчитываются, чтобы цепочка оставалась хронологической.
        static::created(function (CardOperation $operation) {
            if (\Solt\Bonus\Services\LedgerService::isBackdated((int) $operation->card_id, (string) $operation->document_date, $operation->document_time, $operation->id)) {
                \Solt\Bonus\Services\LedgerService::rebuildCard((int) $operation->card_id);
                $operation->refresh();
            }
        });
    }


    /** Кто провёл операцию вручную из админ-панели (null — касса). */
    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return \Illuminate\Database\Eloquent\Factories\Factory
     */
    protected static function newFactory()
    {
        return CardOperationFactory::new();
    }

    /**
     * Получение элемента по реквизитам
     *
     * @param String $short_code
     * @param String $document_number
     * @param String $document_type
     * @return CardOperation
     */
    static function findByRequisites( $short_code, $document_number, $document_type, $pharmacy_number = null, bool $withDeleted = false ){
        $q = self::whereHas('card', function ( $query ) use ($short_code) {
            $query->where('short_code', $short_code);
        })->where('document_number', $document_number)->where('document_type', $document_type)
          ->where('action', '!=', self::$cancel_action);
        if( !$withDeleted ){
            $q->whereNull('deleted_at');
        }
        if( $pharmacy_number !== null && $pharmacy_number !== '' ){
            $q->whereHas('pharmacy', fn ($p) => $p->where('number', (int) $pharmacy_number));
        }
        return $q->orderByDesc('id')->first();
    }

    /**
     * Уже проведённый документ (повтор запроса от кассы).
     * Ключ: карта + аптека + юрлицо (ИНН) + дата + номер + тип документа + вид операции, не погашенный.
     * Один документ может содержать много карт (массовое начисление) и несколько юрлиц
     * (бонусы акции делятся между юрлицами по процентам) — это разные операции.
     */
    static function findDuplicate( int $card_id, ?int $pharmacy_id, ?int $legal_entity_id, string $document_date, string $document_number, string $document_type, int $action ){
        return self::where('card_id', $card_id)
            ->where('pharmacy_id', $pharmacy_id)
            ->where('legal_entity_id', $legal_entity_id)
            ->whereDate('document_date', substr($document_date, 0, 10))
            ->where('document_number', $document_number)
            ->where('document_type', $document_type)
            ->where('action', $action)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * Исходная операция (для сторно)
     */
    public function parent(){
        return $this->belongsTo(CardOperation::class, 'parent_id');
    }

    /**
     * Сторно этой операции, если она отменена
     */
    public function cancellation(){
        return $this->hasOne(CardOperation::class, 'parent_id');
    }

    /**
     * Получение карты
     */
    public function card(){
        return $this->belongsTo(Card::class);
    }

    /**
     * Получение юр. лица
     */
    public function legal_entity(){
        return $this->belongsTo(LegalEntity::class);
    }

    /**
     * Получение аптеки
     */
    public function pharmacy(){
        return $this->belongsTo(Pharmacy::class);
    }
}
