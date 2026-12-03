<?php

namespace Solt\Bonus\Exceptions;

use Illuminate\Http\JsonResponse;
use Solt\Bonus\Models\CardOperation;
use Solt\Bonus\Services\LedgerService;

/**
 * Повтор уже записанного документа. Ответ 409 с данными существующей операции,
 * чтобы касса могла сверить и не слать снова.
 */
class DuplicateOperationException extends \RuntimeException
{
    public function __construct(public readonly CardOperation $existing, string $message = 'Документ уже проведён')
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message'       => $this->getMessage(),
            'error'         => 'DUPLICATE',
            'operation_id'  => $this->existing->id,
            'document_date' => $this->existing->document_date,
            'amount'        => $this->existing->amount,
            'balance'       => LedgerService::cardBalance((int) $this->existing->card_id),
        ], 409);
    }
}
