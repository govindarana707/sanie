<?php declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Foundation.php';
require_once dirname(__DIR__) . '/src/BudgetExcel.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use SanIE\Pilot\{BudgetExcel, BudgetMutationTransport, Failure};

$user = '11111111-1111-4111-8111-111111111111';
$catFood = '22222222-2222-4222-8222-222222222221';
$catTravel = '22222222-2222-4222-8222-222222222222';
$catSalary = '22222222-2222-4222-8222-222222222223';
$subMeals = '33333333-3333-4333-8333-333333333331';
$budgetFood = '44444444-4444-4444-8444-444444444441';
$budgetMeals = '44444444-4444-4444-8444-444444444442';

$data = [
    'data_generation' => 3,
    'categories' => [
        ['id' => $catFood, 'name' => 'Food', 'category_type' => 'expense', 'status' => 'active', 'deleted_at' => null, 'sort_order' => 1],
        ['id' => $catTravel, 'name' => 'Travel', 'category_type' => 'expense', 'status' => 'active', 'deleted_at' => null, 'sort_order' => 2],
        ['id' => $catSalary, 'name' => 'Salary', 'category_type' => 'income', 'status' => 'active', 'deleted_at' => null, 'sort_order' => 3],
    ],
    'subcategories' => [
        ['id' => $subMeals, 'category_id' => $catFood, 'name' => 'Meals', 'status' => 'active', 'deleted_at' => null, 'sort_order' => 1],
    ],
    'budgets' => [
        [
            'id' => $budgetFood,
            'category_id' => $catFood,
            'subcategory_id' => null,
            'name' => 'Food',
            'amount' => '500.00',
            'period' => 'monthly',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'alert_threshold' => 80,
            'is_active' => true,
            'deleted_at' => null,
            'version' => 2,
        ],
        [
            'id' => $budgetMeals,
            'category_id' => $catFood,
            'subcategory_id' => $subMeals,
            'name' => 'Food - Meals',
            'amount' => '200.00',
            'period' => 'monthly',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'alert_threshold' => 80,
            'is_active' => true,
            'deleted_at' => null,
            'version' => 1,
        ],
    ],
];

$checks = 0;
$ok = static function (bool $cond, string $msg) use (&$checks): void {
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
    $checks++;
};

// 1. Export workbook
$xlsx = BudgetExcel::exportWorkbook($data, '2026-12');
$ok(substr($xlsx, 0, 4) === "PK\x03\x04", 'Export produces valid zip/xlsx header');

$tmp = tempnam(sys_get_temp_dir(), 'sanie-test-');
file_put_contents($tmp, $xlsx);
$book = IOFactory::load($tmp);
$info = $book->getSheetByName('Budget Info');
$alloc = $book->getSheetByName('Allocations');
$ok($info !== null && $alloc !== null, 'Both worksheets present');
$ok($info->getCell('B4')->getValue() === '2026-12', 'Budget Info month set');
$ok($info->getCell('B8')->getValue() === 'NPR', 'Budget Info currency is NPR');
$ok($alloc->getColumnDimension('F')->getVisible() === false, 'Category ID column hidden');
$ok($alloc->getColumnDimension('G')->getVisible() === false, 'Subcategory ID column hidden');
$ok($alloc->getCell('B2')->getValue() === 'Food' && (float)$alloc->getCell('D2')->getValue() === 500.0, 'Existing Food allocation exported');
$ok($alloc->getCell('C3')->getValue() === 'Meals' && (float)$alloc->getCell('D3')->getValue() === 200.0, 'Existing Meals allocation exported');
$ok($alloc->getCell('B4')->getValue() === 'Travel' && (string)$alloc->getCell('D4')->getValue() === '', 'Travel exported with blank amount');
$ok($alloc->getCell('B5')->getValue() === null, 'Income category excluded');

// 2. Roundtrip preview: unchanged (Food 500), updated (Meals 250), new (Travel 300.50)
$alloc->setCellValue('D3', 250);
$alloc->setCellValue('D4', 300.50);
$writer = new Xlsx($book);
$writer->save($tmp);
$preview = BudgetExcel::parseAndPreview((string)file_get_contents($tmp), $data);
$ok($preview['month'] === '2026-12', 'Month auto-detected');
$ok($preview['summary'] === ['new' => 1, 'updated' => 1, 'unchanged' => 1, 'skipped' => 0, 'invalid' => 0], 'Summary counts match');
$ok($preview['can_commit'] === true && $preview['has_invalid'] === false, 'Valid batch can commit');
$ok(count($preview['items']) === 2, 'Two mutation items prepared');

// 3. Blank amount skipped, zero amount allowed as intentional new allocation
$alloc->setCellValue('D2', ''); // Food blank => skipped (preserves existing)
$alloc->setCellValue('D4', 0);  // Travel zero => valid new zero allocation
$writer = new Xlsx($book);
$writer->save($tmp);
$zeroPreview = BudgetExcel::parseAndPreview((string)file_get_contents($tmp), $data);
$ok($zeroPreview['summary']['skipped'] === 1, 'Blank amount skipped');
$ok($zeroPreview['summary']['new'] === 1, 'Zero amount marked as new');
$ok($zeroPreview['summary']['invalid'] === 0, 'Zero amount is not invalid');
$ok($zeroPreview['has_invalid'] === false && $zeroPreview['can_commit'] === true, 'Zero batch can commit');
$zeroTravel = array_values(array_filter($zeroPreview['items'], static fn($i) => $i['category_id'] === $catTravel))[0] ?? null;
$ok($zeroTravel !== null && $zeroTravel['amount'] === '0.00', 'Zero amount normalized to 0.00');

// 3b. Negative amount invalid (rejects entire batch)
$alloc->setCellValue('D4', -50);
$writer = new Xlsx($book);
$writer->save($tmp);
$badPreview = BudgetExcel::parseAndPreview((string)file_get_contents($tmp), $data);
$ok($badPreview['summary']['invalid'] === 1, 'Negative amount marked invalid');
$ok($badPreview['has_invalid'] === true && $badPreview['can_commit'] === false && $badPreview['items'] === [], 'Negative row rejects entire batch');

// 4. Reject non-xlsx
$rejected = false;
try {
    BudgetExcel::parseAndPreview('not,an,xlsx', $data);
} catch (Failure $e) {
    $rejected = ($e->status === 400);
}
$ok($rejected, 'Non-xlsx rejected');
@unlink($tmp);

// 5. Commit import via synthetic transport
$_SESSION['auth'] = ['id' => $user, 'access' => 'token'];
$transport = new class implements BudgetMutationTransport {
    public array $calls = [];
    public function request(string $method, string $path, ?array $body = null, ?string $token = null): array { return []; }
    public function budgetRpc(string $rpc, array $arguments, string $token): array {
        $this->calls[] = [$rpc, $arguments];
        return ['month' => $arguments['p_month'], 'created_count' => 1, 'updated_count' => 1, 'budgets' => [], 'replayed' => false];
    }
};

putenv('SANIE_BUDGET_WRITES=0');
$gated = false;
try {
    BudgetExcel::commitImport($transport, $user, BudgetExcel::validateImportInput([
        'month' => '2026-12',
        'data_generation' => 3,
        'request_id' => '55555555-5555-4555-8555-555555555555',
        'items' => $preview['items'],
    ]));
} catch (Failure $e) {
    $gated = ($e->status === 405);
}
$ok($gated, 'Gate blocks import when SANIE_BUDGET_WRITES=0');

putenv('SANIE_BUDGET_WRITES=1');
$res = BudgetExcel::commitImport($transport, $user, BudgetExcel::validateImportInput([
    'month' => '2026-12',
    'data_generation' => 3,
    'request_id' => '55555555-5555-4555-8555-555555555555',
    'items' => $preview['items'],
]));
$ok($res['created_count'] === 1 && $res['updated_count'] === 1 && $transport->calls[0][0] === 'bulk_allocate_monthly_budgets', 'Import calls bulk_allocate_monthly_budgets RPC');

// 6. Mixed batch of zero + positive allocations
$mixedValidated = BudgetExcel::validateImportInput([
    'month' => '2027-01',
    'data_generation' => 3,
    'request_id' => '66666666-6666-4666-8666-666666666666',
    'items' => [
        ['action' => 'create', 'id' => '77777777-7777-4777-8777-777777777771', 'category_id' => $catFood, 'subcategory_id' => null, 'name' => 'Food', 'amount' => '1000.00', 'alert_threshold' => 80],
        ['action' => 'create', 'id' => '77777777-7777-4777-8777-777777777772', 'category_id' => $catTravel, 'subcategory_id' => null, 'name' => 'Travel', 'amount' => '0.00', 'alert_threshold' => 80],
    ],
]);
$mixedRes = BudgetExcel::commitImport($transport, $user, $mixedValidated);
$ok($mixedRes['month'] === '2027-01' && $transport->calls[1][1]['p_items'][1]['amount'] === '0.00', 'Mixed batch preserves 0.00 amount in RPC call');

// 7. Surface clear ZERO_BUDGET_MIGRATION_REQUIRED error when DB rejects zero with VALIDATION_ERROR
$oldDb = new class implements BudgetMutationTransport {
    public function request(string $method, string $path, ?array $body = null, ?string $token = null): array { return []; }
    public function budgetRpc(string $rpc, array $arguments, string $token): array {
        throw new Failure(400, 'VALIDATION_ERROR');
    }
};
$zeroErrCode = null;
try {
    BudgetExcel::commitImport($oldDb, $user, $mixedValidated);
} catch (Failure $e) {
    $zeroErrCode = $e->reason;
}
$ok($zeroErrCode === 'ZERO_BUDGET_MIGRATION_REQUIRED', 'Zero-budget RPC VALIDATION_ERROR mapped to ZERO_BUDGET_MIGRATION_REQUIRED');

echo "$checks Excel budget export, preview, validation and atomic RPC tests PASS.\n";
