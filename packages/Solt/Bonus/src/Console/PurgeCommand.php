<?php

namespace Solt\Bonus\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Solt\Bonus\Models\CardOperation;
use Solt\Bonus\Services\LedgerService;

/**
 * Удалить все движения с датой документа раньше указанной (дата записи не учитывается)
 * и пересчитать остатки оставшихся. Применяется перед повторным вводом остатков из 1С:
 *   bonus:purge-before 2026-01-01 --force
 *   bonus:import --date=2025-12-31
 */
class PurgeCommand extends Command
{
    protected $signature = 'bonus:purge-before {date : Дата документа (ГГГГ-ММ-ДД); операции раньше неё удаляются} {--force : Без вопроса}';

    protected $description = 'Удалить операции с датой документа раньше указанной и пересчитать остатки';

    public function handle(): int
    {
        try {
            $date = Carbon::parse($this->argument('date'))->format('Y-m-d');
        } catch (\Throwable) {
            $this->error('Неверная дата: ' . $this->argument('date'));
            return self::FAILURE;
        }

        $n = CardOperation::where('document_date', '<', $date)->count();
        $keep = CardOperation::where('document_date', '>=', $date)->count();
        $this->line("Операций с датой документа до {$date}: {$n}; останется: {$keep}");
        if ($n === 0) {
            $this->info('Удалять нечего.');
            return self::SUCCESS;
        }
        if (!$this->option('force') && !$this->confirm('Удалить их и пересчитать остатки оставшихся?')) {
            return self::FAILURE;
        }

        $r = LedgerService::purgeBefore($date);
        $this->info("Удалено операций: {$r['operations']} (включая сторно удалённых), пересчитано карт: {$r['cards']}.");
        return self::SUCCESS;
    }
}
