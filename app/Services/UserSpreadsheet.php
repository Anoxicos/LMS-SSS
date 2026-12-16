<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Throwable;

class UserSpreadsheet
{
    private const MAX_ROWS = 200;

    public function template(string $filename, array $columns)
    {
        return response(implode(',', $columns)."\r\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function import(UploadedFile $file, array $rules, int $companyId, string $role): int
    {
        $rows = $this->rows($file, $rules);
        $errors = [];
        $seen = [];
        $uniqueColumns = array_intersect(['email', 'passport_number'], array_keys($rules));

        foreach ($rows as $number => $row) {
            $validator = Validator::make($row, $rules);
            $message = $validator->errors()->first();

            if ($message === '') {
                foreach ($uniqueColumns as $column) {
                    $value = mb_strtolower($row[$column]);
                    if (isset($seen[$column][$value])) {
                        $message = __(
                            $column === 'email'
                                ? 'This email also appears in row :row.'
                                : 'This passport number or CIN also appears in row :row.',
                            ['row' => $seen[$column][$value]]
                        );
                        break;
                    }
                    $seen[$column][$value] = $number;
                }
            }

            if ($message !== '') {
                $errors["rows.$number"] = __('Row :row', ['row' => $number]).': '.$message;
                if (count($errors) === 10) {
                    break;
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        try {
            DB::transaction(function () use ($rows, $companyId, $role) {
                foreach ($rows as $row) {
                    $user = User::create($row + [
                        'company_id' => $companyId,
                        'status' => 'active',
                        'password' => Hash::make(Str::random(40)),
                    ]);
                    $user->assignRole($role);
                }
            });
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'file' => __('No accounts were imported. Check the file and try again.'),
            ]);
        }

        return count($rows);
    }

    private function rows(UploadedFile $file, array $rules): array
    {
        $type = match (strtolower($file->getClientOriginalExtension())) {
            'csv' => 'Csv',
            'xls' => 'Xls',
            'xlsx' => 'Xlsx',
            default => null,
        };

        if (!$type) {
            throw ValidationException::withMessages(['file' => __('Choose a CSV, XLS or XLSX file.')]);
        }

        try {
            $path = $file->getPathname();
            $reader = IOFactory::createReader($type);
            if (!$reader->canRead($path)) {
                throw new \UnexpectedValueException();
            }

            if ($reader instanceof Csv) {
                $reader->setInputEncoding(Csv::GUESS_ENCODING);
            } else {
                $reader->setLoadSheetsOnly($reader->listWorksheetNames($path)[0]);
            }

            $filter = new class(self::MAX_ROWS + 1) implements IReadFilter {
                public bool $overflow = false;

                public function __construct(private int $lastRow) {}

                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    if ($row > $this->lastRow) {
                        $this->overflow = true;

                        return false;
                    }

                    return strlen($columnAddress) === 1;
                }
            };

            $book = $reader->setReadDataOnly(true)
                ->setReadEmptyCells(false)
                ->setReadFilter($filter)
                ->load($path);
            $records = $book->getSheet(0)->toArray(null, false, false, true);
            $book->disconnectWorksheets();
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'file' => __('The spreadsheet could not be read. Save it again as CSV, XLS or XLSX and retry.'),
            ]);
        }

        if ($filter->overflow) {
            throw ValidationException::withMessages([
                'file' => __('Use at most :count rows below the header. Split larger files before importing.', ['count' => self::MAX_ROWS]),
            ]);
        }

        $header = array_map(fn ($cell) => strtolower(trim((string) $cell)), $records[1] ?? []);
        $columns = [];
        $required = array_keys(array_filter($rules, fn ($fieldRules) => in_array('required', $fieldRules, true)));
        foreach (array_keys($rules) as $name) {
            $matches = array_keys($header, $name, true);
            if (count($matches) > 1 || (!$matches && in_array($name, $required, true))) {
                throw ValidationException::withMessages([
                    'file' => __('Include each required column once in the first row (:columns).', [
                        'columns' => implode(', ', $required),
                    ]),
                ]);
            }
            if ($matches) {
                $columns[$name] = $matches[0];
            }
        }

        $rows = [];
        unset($records[1]);

        foreach ($records as $number => $record) {
            $row = [];
            foreach ($columns as $name => $column) {
                $value = $record[$column];
                if ($name === 'date_of_birth' && $type !== 'Csv'
                    && (is_int($value) || is_float($value)) && $value >= 1 && $value < 2958466) {
                    $value = Date::excelToDateTimeObject($value)->format('Y-m-d');
                }
                $row[$name] = trim((string) $value);
            }

            if (implode('', $row) === '') {
                continue;
            }
            $row['email'] = strtolower($row['email']);
            $rows[$number] = array_map(fn ($value) => $value === '' ? null : $value, $row);
        }

        if (!$rows) {
            throw ValidationException::withMessages([
                'file' => __('Add at least one row below the header and upload the file again.'),
            ]);
        }

        return $rows;
    }
}
