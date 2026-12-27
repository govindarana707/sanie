<?php declare(strict_types=1);
namespace SanIE\Pilot;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class BudgetExcel
{
    public const TEMPLATE_NAME = 'SanIE Monthly Budget Allocation';
    public const TEMPLATE_VERSION = '1.0';
    public const CURRENCY = 'NPR';

    public static function validateMonth(string $month): array
    {
        if (!preg_match('/^([1-9]\d{3})-(0[1-9]|1[0-2])$/D', $month, $m)) {
            throw new Failure(400, 'VALIDATION_ERROR');
        }
        $start = $month . '-01';
        $dt = new \DateTimeImmutable($start, new \DateTimeZone('Asia/Kathmandu'));
        return [
            'month' => $month,
            'year' => (int)$m[1],
            'month_number' => (int)$m[2],
            'month_name' => $dt->format('F'),
            'start' => $start,
            'end' => $dt->format('Y-m-t'),
        ];
    }

    public static function exportWorkbook(array $data, string $month): string
    {
        $meta = self::validateMonth($month);
        $start = $meta['start'];
        $end = $meta['end'];

        $categories = array_values(array_filter(
            $data['categories'] ?? [],
            static fn($c) => ($c['category_type'] ?? '') === 'expense'
                && ($c['status'] ?? '') === 'active'
                && ($c['deleted_at'] ?? null) === null
        ));
        usort($categories, static fn($a, $b) => (($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0)) ?: strcasecmp((string)$a['name'], (string)$b['name']));

        $subsByCat = [];
        foreach ($data['subcategories'] ?? [] as $s) {
            if (($s['status'] ?? '') !== 'active' || ($s['deleted_at'] ?? null) !== null) {
                continue;
            }
            $subsByCat[$s['category_id']][] = $s;
        }
        foreach ($subsByCat as &$list) {
            usort($list, static fn($a, $b) => (($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0)) ?: strcasecmp((string)$a['name'], (string)$b['name']));
        }
        unset($list);

        $existingByScope = [];
        foreach ($data['budgets'] ?? [] as $b) {
            if (($b['is_active'] ?? false) !== true || ($b['deleted_at'] ?? null) !== null) {
                continue;
            }
            if (($b['period'] ?? '') !== 'monthly' || ($b['start_date'] ?? '') !== $start || ($b['end_date'] ?? '') !== $end) {
                continue;
            }
            $scopeKey = ($b['category_id'] ?? '') . '|' . ($b['subcategory_id'] ?? '');
            $existingByScope[$scopeKey] = $b;
        }

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('SanIE')
            ->setTitle(self::TEMPLATE_NAME . ' - ' . $month);

        // Worksheet 1: Budget Info
        $infoSheet = $spreadsheet->getActiveSheet();
        $infoSheet->setTitle('Budget Info');
        $infoSheet->setCellValue('A1', 'Field');
        $infoSheet->setCellValue('B1', 'Value');
        $infoRows = [
            ['Template Name', self::TEMPLATE_NAME],
            ['Year', $meta['year']],
            ['Month', $meta['month']],
            ['Month Name', $meta['month_name']],
            ['Period Start', $start],
            ['Period End', $end],
            ['Currency', self::CURRENCY],
            ['Template Version', self::TEMPLATE_VERSION],
            ['Instructions', 'Enter 0 or positive NPR amounts in the Allocations sheet. Leave Budget Amount blank to skip or preserve an existing allocation. Do not modify hidden ID columns.'],
        ];
        $r = 2;
        foreach ($infoRows as [$label, $val]) {
            $infoSheet->setCellValue('A' . $r, $label);
            if (is_int($val)) {
                $infoSheet->setCellValueExplicit('B' . $r, $val, DataType::TYPE_NUMERIC);
            } else {
                $infoSheet->setCellValueExplicit('B' . $r, (string)$val, DataType::TYPE_STRING);
            }
            $r++;
        }
        $infoSheet->getStyle('A1:B1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
        ]);
        $infoSheet->getStyle('A2:A10')->getFont()->setBold(true);
        $infoSheet->getColumnDimension('A')->setWidth(22);
        $infoSheet->getColumnDimension('B')->setWidth(64);

        // Worksheet 2: Allocations
        $allocSheet = $spreadsheet->createSheet();
        $allocSheet->setTitle('Allocations');
        $headers = ['S.N.', 'Category', 'Subcategory', 'Budget Amount', 'Remarks', 'Category ID', 'Subcategory ID'];
        foreach ($headers as $idx => $header) {
            $col = chr(ord('A') + $idx);
            $allocSheet->setCellValue($col . '1', $header);
        }
        $allocSheet->getStyle('A1:E1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $rowNum = 2;
        $sn = 1;
        $writeRow = static function (string $catName, string $subName, string $catId, ?string $subId) use (&$rowNum, &$sn, $allocSheet, $existingByScope): void {
            $scopeKey = $catId . '|' . ($subId ?? '');
            $existing = $existingByScope[$scopeKey] ?? null;

            $allocSheet->setCellValueExplicit('A' . $rowNum, $sn, DataType::TYPE_NUMERIC);
            $allocSheet->setCellValueExplicit('B' . $rowNum, $catName, DataType::TYPE_STRING);
            $allocSheet->setCellValueExplicit('C' . $rowNum, $subName, DataType::TYPE_STRING);
            if ($existing !== null) {
                $allocSheet->setCellValueExplicit('D' . $rowNum, (float)bcadd((string)$existing['amount'], '0', 2), DataType::TYPE_NUMERIC);
                $allocSheet->getStyle('D' . $rowNum)->getNumberFormat()->setFormatCode('#,##0.00');
                $allocSheet->setCellValueExplicit('E' . $rowNum, 'Existing allocation', DataType::TYPE_STRING);
            } else {
                $allocSheet->setCellValue('D' . $rowNum, '');
                $allocSheet->setCellValue('E' . $rowNum, '');
            }
            $allocSheet->setCellValueExplicit('F' . $rowNum, $catId, DataType::TYPE_STRING);
            $allocSheet->setCellValueExplicit('G' . $rowNum, $subId ?? '', DataType::TYPE_STRING);
            $sn++;
            $rowNum++;
        };

        foreach ($categories as $cat) {
            $writeRow((string)$cat['name'], '', (string)$cat['id'], null);
            foreach ($subsByCat[$cat['id']] ?? [] as $sub) {
                $writeRow((string)$cat['name'], (string)$sub['name'], (string)$cat['id'], (string)$sub['id']);
            }
        }

        if ($rowNum > 2) {
            $allocSheet->getStyle('A1:E' . ($rowNum - 1))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $allocSheet->getStyle('D2:D' . ($rowNum - 1))->getNumberFormat()->setFormatCode('#,##0.00');
        }
        $allocSheet->getColumnDimension('A')->setWidth(8);
        $allocSheet->getColumnDimension('B')->setWidth(28);
        $allocSheet->getColumnDimension('C')->setWidth(28);
        $allocSheet->getColumnDimension('D')->setWidth(18);
        $allocSheet->getColumnDimension('E')->setWidth(32);
        $allocSheet->getColumnDimension('F')->setVisible(false);
        $allocSheet->getColumnDimension('G')->setVisible(false);
        $allocSheet->freezePane('A2');

        $spreadsheet->setActiveSheetIndex(1);

        $tmp = tempnam(sys_get_temp_dir(), 'sanie-xlsx-');
        if ($tmp === false) {
            throw new Failure(500);
        }
        try {
            $writer = new Xlsx($spreadsheet);
            $writer->save($tmp);
            $bytes = file_get_contents($tmp);
            if ($bytes === false) {
                throw new Failure(500);
            }
            return $bytes;
        } finally {
            @unlink($tmp);
            $spreadsheet->disconnectWorksheets();
        }
    }

    public static function parseAndPreview(string $binaryXlsx, array $data): array
    {
        if (strlen($binaryXlsx) < 4 || substr($binaryXlsx, 0, 4) !== "PK\x03\x04") {
            throw new Failure(400, 'VALIDATION_ERROR');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'sanie-import-');
        if ($tmp === false) {
            throw new Failure(500);
        }
        try {
            file_put_contents($tmp, $binaryXlsx);
            try {
                $reader = IOFactory::createReader('Xlsx');
                $reader->setReadDataOnly(true);
                $spreadsheet = $reader->load($tmp);
            } catch (\Throwable $e) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }

            $infoSheet = $spreadsheet->getSheetByName('Budget Info');
            $allocSheet = $spreadsheet->getSheetByName('Allocations');
            if ($infoSheet === null || $allocSheet === null) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }

            $info = [];
            foreach ($infoSheet->toArray(null, true, false, false) as $idx => $row) {
                if ($idx === 0) {
                    continue;
                }
                $k = trim((string)($row[0] ?? ''));
                if ($k !== '') {
                    $info[$k] = trim((string)($row[1] ?? ''));
                }
            }

            if (($info['Template Name'] ?? '') !== self::TEMPLATE_NAME
                || ($info['Template Version'] ?? '') !== self::TEMPLATE_VERSION
                || strtoupper((string)($info['Currency'] ?? '')) !== self::CURRENCY) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }

            $rawMonth = $info['Month'] ?? '';
            $rawYear = $info['Year'] ?? '';
            if (preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/', $rawMonth)) {
                $month = $rawMonth;
            } elseif (preg_match('/^[1-9]\d{3}$/', $rawYear) && preg_match('/^(0?[1-9]|1[0-2])$/', $rawMonth)) {
                $month = $rawYear . '-' . str_pad($rawMonth, 2, '0', STR_PAD_LEFT);
            } else {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            $meta = self::validateMonth($month);
            if ((isset($info['Period Start']) && $info['Period Start'] !== '' && $info['Period Start'] !== $meta['start'])
                || (isset($info['Period End']) && $info['Period End'] !== '' && $info['Period End'] !== $meta['end'])) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }

            $catsById = [];
            foreach ($data['categories'] ?? [] as $c) {
                $catsById[$c['id']] = $c;
            }
            $subsById = [];
            foreach ($data['subcategories'] ?? [] as $s) {
                $subsById[$s['id']] = $s;
            }

            $existingExact = [];
            $overlappingNonMonthly = [];
            foreach ($data['budgets'] ?? [] as $b) {
                if (($b['is_active'] ?? false) !== true || ($b['deleted_at'] ?? null) !== null) {
                    continue;
                }
                if ($b['start_date'] > $meta['end'] || $b['end_date'] < $meta['start']) {
                    continue;
                }
                $scopeKey = ($b['category_id'] ?? '') . '|' . ($b['subcategory_id'] ?? '');
                if (($b['period'] ?? '') === 'monthly' && $b['start_date'] === $meta['start'] && $b['end_date'] === $meta['end']) {
                    $existingExact[$scopeKey] = $b;
                } else {
                    $overlappingNonMonthly[$scopeKey] = $b;
                }
            }

            $rows = [];
            $items = [];
            $summary = ['new' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'invalid' => 0];
            $seenScopes = [];

            $sheetRows = $allocSheet->toArray(null, true, false, false);
            if (count($sheetRows) < 1) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            $header = array_map(static fn($v) => trim((string)($v ?? '')), array_slice($sheetRows[0], 0, 7));
            if ($header !== ['S.N.', 'Category', 'Subcategory', 'Budget Amount', 'Remarks', 'Category ID', 'Subcategory ID']) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }

            for ($i = 1, $n = count($sheetRows); $i < $n; $i++) {
                $r = $sheetRows[$i];
                $sn = trim((string)($r[0] ?? ''));
                $catName = trim((string)($r[1] ?? ''));
                $subName = trim((string)($r[2] ?? ''));
                $rawAmount = $r[3] ?? null;
                $amountStr = $rawAmount === null ? '' : trim((string)$rawAmount);
                $remarks = trim((string)($r[4] ?? ''));
                $catId = trim((string)($r[5] ?? ''));
                $subId = trim((string)($r[6] ?? ''));

                if ($sn === '' && $catName === '' && $subName === '' && $amountStr === '' && $catId === '' && $subId === '') {
                    continue;
                }

                $entry = [
                    'row_number' => $i + 1,
                    'sn' => $sn,
                    'category' => $catName,
                    'subcategory' => $subName,
                    'category_id' => $catId !== '' ? $catId : null,
                    'subcategory_id' => $subId !== '' ? $subId : null,
                    'raw_amount' => $amountStr,
                    'remarks' => $remarks,
                    'old_amount' => null,
                    'new_amount' => null,
                    'status' => 'invalid',
                    'reason' => null,
                ];

                // Validate category/subcategory IDs
                if (!uuid($catId) || !isset($catsById[$catId])) {
                    $entry['reason'] = 'Missing or unknown Category ID.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }
                $cat = $catsById[$catId];
                if (($cat['category_type'] ?? '') !== 'expense' || ($cat['status'] ?? '') !== 'active' || ($cat['deleted_at'] ?? null) !== null) {
                    $entry['reason'] = 'Category is inactive or not an expense category.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }

                $sub = null;
                if ($subId !== '') {
                    if (!uuid($subId) || !isset($subsById[$subId])) {
                        $entry['reason'] = 'Unknown Subcategory ID.';
                        $summary['invalid']++;
                        $rows[] = $entry;
                        continue;
                    }
                    $sub = $subsById[$subId];
                    if (($sub['category_id'] ?? '') !== $catId || ($sub['status'] ?? '') !== 'active' || ($sub['deleted_at'] ?? null) !== null) {
                        $entry['reason'] = 'Subcategory is inactive or does not belong to the category.';
                        $summary['invalid']++;
                        $rows[] = $entry;
                        continue;
                    }
                }

                $scopeKey = $catId . '|' . $subId;
                if (isset($seenScopes[$scopeKey])) {
                    $entry['reason'] = 'Duplicate category/subcategory row in workbook.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }
                $seenScopes[$scopeKey] = true;

                $existing = $existingExact[$scopeKey] ?? null;
                if ($existing !== null) {
                    $entry['old_amount'] = bcadd((string)$existing['amount'], '0', 2);
                }

                // Blank amount => skip / preserve existing
                if ($amountStr === '') {
                    $entry['status'] = 'skipped';
                    $entry['reason'] = $existing !== null ? 'Blank amount; existing allocation preserved.' : 'Blank amount; skipped.';
                    $summary['skipped']++;
                    $rows[] = $entry;
                    continue;
                }

                // Normalize numeric string (strip grouping commas if user formatted manually)
                $cleanAmount = str_replace([',', ' '], '', $amountStr);
                if (!preg_match('/^-?\d+(?:\.\d+)?$/', $cleanAmount)) {
                    $entry['reason'] = 'Invalid numeric amount.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }
                if (preg_match('/^-/', $cleanAmount)) {
                    $entry['reason'] = 'Amount cannot be negative.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }
                if (preg_match('/\.(\d{3,})$/', $cleanAmount)) {
                    $entry['reason'] = 'Amount cannot have more than 2 decimal places.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }
                if (!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/', $cleanAmount)) {
                    $entry['reason'] = 'Amount exceeds maximum supported digits.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }
                $normalizedAmount = bcadd($cleanAmount, '0', 2);
                if (bccomp($normalizedAmount, '0', 2) < 0) {
                    $entry['reason'] = 'Amount cannot be negative.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }

                if (isset($overlappingNonMonthly[$scopeKey])) {
                    $entry['reason'] = 'An overlapping non-monthly or custom-range budget already exists in this month.';
                    $summary['invalid']++;
                    $rows[] = $entry;
                    continue;
                }

                $entry['new_amount'] = $normalizedAmount;
                $budgetName = trim((string)$cat['name'] . ($sub !== null ? ' - ' . (string)$sub['name'] : ''));
                if (mb_strlen($budgetName) > 100) {
                    $budgetName = mb_substr($budgetName, 0, 100);
                }

                if ($existing !== null) {
                    if (bccomp((string)$existing['amount'], $normalizedAmount, 2) === 0) {
                        $entry['status'] = 'unchanged';
                        $entry['reason'] = 'Matches current allocation.';
                        $summary['unchanged']++;
                    } else {
                        $entry['status'] = 'updated';
                        $entry['reason'] = 'Updates existing monthly allocation.';
                        $summary['updated']++;
                        $items[] = [
                            'action' => 'update',
                            'id' => $existing['id'],
                            'expected_version' => (int)$existing['version'],
                            'category_id' => $catId,
                            'subcategory_id' => $subId !== '' ? $subId : null,
                            'name' => $existing['name'],
                            'amount' => $normalizedAmount,
                            'alert_threshold' => (float)($existing['alert_threshold'] ?? 80),
                        ];
                    }
                } else {
                    $entry['status'] = 'new';
                    $entry['reason'] = 'Creates new monthly allocation.';
                    $summary['new']++;
                    $items[] = [
                        'action' => 'create',
                        'id' => self::uuidV4(),
                        'category_id' => $catId,
                        'subcategory_id' => $subId !== '' ? $subId : null,
                        'name' => $budgetName,
                        'amount' => $normalizedAmount,
                        'alert_threshold' => 80,
                    ];
                }

                $rows[] = $entry;
            }

            return [
                'month' => $meta['month'],
                'year' => $meta['year'],
                'period_start' => $meta['start'],
                'period_end' => $meta['end'],
                'currency' => self::CURRENCY,
                'template_version' => self::TEMPLATE_VERSION,
                'data_generation' => $data['data_generation'],
                'summary' => $summary,
                'has_invalid' => $summary['invalid'] > 0,
                'can_commit' => $summary['invalid'] === 0 && ($summary['new'] + $summary['updated']) > 0,
                'rows' => $rows,
                'items' => $summary['invalid'] === 0 ? $items : [],
            ];
        } finally {
            @unlink($tmp);
            if (isset($spreadsheet)) {
                $spreadsheet->disconnectWorksheets();
            }
        }
    }

    public static function validateImportInput(array $in): array
    {
        $fields = ['month', 'data_generation', 'request_id', 'items'];
        if (array_diff(array_keys($in), $fields) || array_diff($fields, array_keys($in))) {
            throw new Failure(400, 'VALIDATION_ERROR');
        }
        $meta = self::validateMonth((string)($in['month'] ?? ''));
        if (!uuid($in['request_id'] ?? null) || !is_int($in['data_generation'] ?? null) || $in['data_generation'] < 1) {
            throw new Failure(400, 'VALIDATION_ERROR');
        }
        if (!is_array($in['items'] ?? null) || count($in['items']) < 1 || count($in['items']) > 500) {
            throw new Failure(400, 'VALIDATION_ERROR');
        }
        $cleanItems = [];
        foreach ($in['items'] as $item) {
            if (!is_array($item)) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            $action = $item['action'] ?? null;
            if (!in_array($action, ['create', 'update'], true)) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            if (!uuid($item['id'] ?? null)) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            $catId = $item['category_id'] ?? null;
            $subId = $item['subcategory_id'] ?? null;
            if (($catId !== null && !uuid($catId)) || ($subId !== null && !uuid($subId)) || ($subId !== null && $catId === null)) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            $amount = $item['amount'] ?? null;
            if (!is_string($amount) || !preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $amount) || bccomp($amount, '0', 2) < 0) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            $threshold = $item['alert_threshold'] ?? 80;
            if ((!is_int($threshold) && !is_float($threshold)) || !is_finite((float)$threshold) || $threshold < 0 || $threshold > 100) {
                throw new Failure(400, 'VALIDATION_ERROR');
            }
            $clean = [
                'action' => $action,
                'id' => $item['id'],
                'category_id' => $catId,
                'subcategory_id' => $subId,
                'name' => $name,
                'amount' => bcadd($amount, '0', 2),
                'alert_threshold' => $threshold,
            ];
            if ($action === 'update') {
                if (!is_int($item['expected_version'] ?? null) || $item['expected_version'] < 1) {
                    throw new Failure(400, 'VALIDATION_ERROR');
                }
                $clean['expected_version'] = $item['expected_version'];
            }
            $cleanItems[] = $clean;
        }

        return [
            'month' => $meta['month'],
            'data_generation' => $in['data_generation'],
            'request_id' => $in['request_id'],
            'items' => $cleanItems,
        ];
    }

    public static function commitImport(BudgetMutationTransport $transport, string $user, array $validated): array
    {
        if (!BudgetMutations::enabled()) {
            throw new Failure(405);
        }
        if (!uuid($user) || ($_SESSION['auth']['id'] ?? null) !== $user || !is_string($_SESSION['auth']['access'] ?? null)) {
            throw new Failure(401);
        }
        try {
            $result = $transport->budgetRpc('bulk_allocate_monthly_budgets', [
                'p_month' => $validated['month'],
                'p_items' => $validated['items'],
                'p_request' => $validated['request_id'],
                'p_generation' => $validated['data_generation'],
            ], $_SESSION['auth']['access']);
        } catch (Failure $e) {
            if ($e->reason === 'VALIDATION_ERROR') {
                foreach ($validated['items'] as $item) {
                    if (bccomp((string)$item['amount'], '0', 2) === 0) {
                        throw new Failure(409, 'ZERO_BUDGET_MIGRATION_REQUIRED');
                    }
                }
            }
            throw $e;
        }

        if (!is_array($result)
            || ($result['month'] ?? null) !== $validated['month']
            || !is_int($result['created_count'] ?? null)
            || !is_int($result['updated_count'] ?? null)
            || !is_bool($result['replayed'] ?? null)) {
            throw new Failure(503, 'UNKNOWN_OUTCOME');
        }
        return $result;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
