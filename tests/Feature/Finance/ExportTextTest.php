<?php

use App\Exports\AccountingEvent\Export as AccountingEventExport;
use App\Exports\Requisition\Export as RequisitionExport;
use App\Models\AccountingEvent;
use App\Models\Requisition;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

const TYPED_FORMULA = '=HYPERLINK("https://example.org","Open")';

/**
 * The data type of the cell holding the typed value, or null when no cell holds it.
 */
function typedCellType(object $export): ?string
{
    $path = tempnam(sys_get_temp_dir(), 'prf') . '.xlsx';
    file_put_contents($path, Excel::raw($export, ExcelFormat::XLSX));

    foreach (IOFactory::load($path)->getActiveSheet()->getRowIterator() as $row) {
        foreach ($row->getCellIterator() as $cell) {
            if ($cell->getValue() === TYPED_FORMULA) {
                return $cell->getDataType();
            }
        }
    }

    return null;
}

it('stores typed text in the accounting event export as text', function () {
    $event = AccountingEvent::factory()->create(['description' => TYPED_FORMULA]);

    expect(typedCellType(new AccountingEventExport($event->id)))->toBe(DataType::TYPE_STRING);
});

it('stores typed text in the requisition export as text', function () {
    $event = AccountingEvent::factory()->create(['description' => TYPED_FORMULA]);
    $requisition = Requisition::factory()->for($event)->create();

    expect(typedCellType(new RequisitionExport($requisition->id)))->toBe(DataType::TYPE_STRING);
});
