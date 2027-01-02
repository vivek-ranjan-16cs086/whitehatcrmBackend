<?php

namespace App\Support;

use App\Imports\AdminLeadsImport;
use App\Models\Lead;
use App\Services\LeadEnumOptions;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class LeadImportTemplate
{
    public function workbook(LeadEnumOptions $enums, array $assignees = []): Spreadsheet
    {
        $workbook = new Spreadsheet();
        $leads = $workbook->getActiveSheet()->setTitle('Leads');
        $labels = array_map(Str::headline(...), AdminLeadsImport::HEADINGS);
        $leads->fromArray([$labels]);
        $leads->freezePane('B2');
        $leads->getStyle('1:1')->getFont()->setBold(true);
        $leads->getDefaultColumnDimension()->setWidth(21);
        $leads->getColumnDimension('B')->setWidth(18);
        $leads->getColumnDimension('G')->setWidth(23);
        $leads->getStyle('B:B')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $leads->getStyle('G:G')->getNumberFormat()->setFormatCode('yyyy-mm-dd hh:mm');
        $leads->getDataValidation('G2')
            ->setSqref('G2:G1048576')
            ->setType(DataValidation::TYPE_DATE)
            ->setOperator(DataValidation::OPERATOR_BETWEEN)
            ->setFormula1('1')
            ->setFormula2('2958465')
            ->setAllowBlank(true)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setShowErrorMessage(true)
            ->setError('Enter a valid follow-up date, such as 2026-11-26.');
        $visitColumn = Coordinate::stringFromColumnIndex(array_search('visit_date', AdminLeadsImport::HEADINGS, true) + 1);
        $leads->getStyle($visitColumn.':'.$visitColumn)->getNumberFormat()->setFormatCode('yyyy-mm-dd hh:mm');

        $choices = $workbook->createSheet()->setTitle('Choices');
        $choices->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        foreach (AdminLeadsImport::HEADINGS as $index => $field) {
            if ($field === 'project_name') {
                $values = Lead::query()->whereNotNull($field)->where($field, '!=', '')
                    ->distinct()->orderBy($field)->pluck($field)->all();
            } elseif ($field === 'assigned_to') {
                $values = array_values($assignees);
            } elseif (isset(config('lead-enums')[$field])) {
                $values = array_column($enums->options($field), 'label');
            } else {
                continue;
            }

            if ($values === []) {
                continue;
            }

            $column = Coordinate::stringFromColumnIndex($index + 1);
            foreach ($values as $row => $value) {
                $choices->setCellValueExplicit($column.($row + 1), $value, DataType::TYPE_STRING);
            }
            $rangeName = 'lead_import_'.$field;
            $workbook->addNamedRange(new NamedRange(
                $rangeName, $choices, '$'.$column.'$1:$'.$column.'$'.count($values),
            ));

            $leads->getDataValidation($column.'2')
                ->setSqref($column.'2:'.$column.'1048576')
                ->setType(DataValidation::TYPE_LIST)
                ->setFormula1($rangeName)
                ->setAllowBlank(true)
                ->setShowDropDown(true)
                ->setErrorStyle(DataValidation::STYLE_STOP)
                ->setShowErrorMessage(true)
                ->setError('Choose a value from the dropdown.');
        }

        return $workbook;
    }
}
