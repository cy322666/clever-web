<?php

namespace Tests\Unit\YClients;

use App\Filament\Resources\Integrations\YClients\Pages\ListYClients;
use App\Models\Integrations\YClients\Record;
use Filament\Tables\Table;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecordExportStatusTest extends TestCase
{
    #[DataProvider('statuses')]
    public function test_export_status_distinguishes_pending_success_and_actual_failure(?string $status, string $label, string $color, string $icon): void
    {
        $page = new class extends ListYClients {
            public function initializeTable(): Table
            {
                return $this->table = $this->table(Table::make($this));
            }
        };
        $column = $page->initializeTable()->getColumn('status');
        $column->record((new Record)->forceFill(['id' => 1, 'status' => $status]));
        $state = $column->getState();
        $this->assertSame($label, $column->formatState($state));
        $this->assertSame($color, $column->getColor($state));
        $this->assertSame($icon, $column->getIcon($state));
    }

    public static function statuses(): array
    {
        return [
            [null, 'В очереди', 'gray', 'heroicon-o-clock'],
            [Record::STATUS_PENDING, 'В очереди', 'gray', 'heroicon-o-clock'],
            [Record::STATUS_SUCCESS, 'Выгружено', 'success', 'heroicon-o-check-circle'],
            [Record::STATUS_FAILED, 'Ошибка', 'danger', 'heroicon-o-x-circle'],
        ];
    }

    public function test_pending_zero_filter_is_not_ignored_as_false(): void
    {
        $page = new ListYClients;
        $filter = $page->table(Table::make($page))->getFilter('status');
        $query = $filter->apply(Record::query(), ['value' => Record::STATUS_PENDING]);
        $this->assertSame([Record::STATUS_PENDING], $query->getBindings());
        $this->assertStringContainsString($query->getQuery()->getGrammar()->wrap('status').' is null', $query->toSql());
    }
}
