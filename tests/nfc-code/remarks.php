<?php

declare(strict_types=1);

use app\common\enum\AdminTerminalEnum;
use app\common\model\merchant\NfcCode;
use app\common\service\merchant\NfcCodeService;

require __DIR__ . '/store-binding.php';

request()->source = AdminTerminalEnum::PLATFORM;
request()->tenantId = null;
$generated = NfcCodeService::generate(7, 260, 4, '  十二月首批 😀  ');
same(260, NfcCode::where(['batch_no' => $generated['batch_no'], 'remark' => '十二月首批 😀'])->count(),
    'Every inserted chunk stores the same normalized batch remark while assigning the tenant');
$before = NfcCode::count();
rejected(fn () => NfcCodeService::generate(7, 1, null, str_repeat('字', 256)), 'Oversized batch remarks are rejected');
same($before, NfcCode::count(), 'Invalid batch remarks leave stock unchanged');

$splitId = (int)NfcCode::where('code', 'TEN401')->value('id');
$sharedId = (int)NfcCode::where('code', 'TEN501')->value('id');
NfcCodeService::updateRemark($splitId, '首批 100%_!');
NfcCodeService::updateRemark($sharedId, '首批 100XX!');
$platform = NfcCodeService::adminLists(['tenant_id' => 4, 'user_id' => 11, 'remark' => '100%_!', 'page_size' => 1]);
same(1, $platform['count'], 'Combined filters use the same conditions for count and rows');
same('TEN401', $platform['lists'][0]['code'], 'Combined filters match the current owner of a split-table store');
same(11, (int)$platform['lists'][0]['bound_user_id'], 'Filtered split owner ID is returned');
same(100, $platform['lists'][0]['activated_at'], 'Editing preserves the original binding timestamp');
same(2, NfcCodeService::adminLists(['user_id' => 11])['count'], 'Platform user filter finds split tenants without tenant selection');
same(1, NfcCodeService::adminLists(['user_id' => 10])['count'], 'Overlapping physical store IDs do not mix tenants');
same(1, NfcCodeService::adminLists(['remark' => '100%_!'])['count'], 'Remark search treats wildcard characters literally');
same([4], array_column(NfcCodeService::tenantChoices('4', true), 'id'), 'Filtering tenant options match existing assigned stock');
$connection->execute("INSERT INTO la_tenant (id,name,sn,tactics) VALUES (6,'旧租户','unprovisioned',1)");
$connection->execute("INSERT INTO la_merchant_store VALUES (6,6,12,'旧门店',NULL)");
NfcCode::query()->insert([
    'code' => 'OLD006', 'batch_no' => 'legacy', 'tenant_id' => 6, 'store_id' => 6,
    'created_admin_id' => 7, 'create_time' => 1, 'update_time' => 1,
]);
same(['OLD006'], array_column(NfcCodeService::adminLists(['user_id' => 12])['lists'], 'code'),
    'A tenant without a split store table is read from shared storage');

request()->source = AdminTerminalEnum::TENANT;
request()->tenantId = 4;
same([11], array_column(NfcCodeService::userChoices('1380000'), 'id'), 'User picker searches the current tenant’s bound owners');
same([], NfcCodeService::userChoices('10'), 'Previous store owners do not appear in the filter picker');
same(1, NfcCodeService::tenantLists(['user_id' => 11, 'remark' => '首批', 'tenant_id' => 5])['count'],
    'Tenant filter uses authenticated tenant and current store owner');
rejected(fn () => NfcCodeService::updateRemark($sharedId, '越权'), 'Tenant update cannot edit another tenant’s card');
rejected(fn () => NfcCodeService::updateRemark($splitId, null), 'Missing remarks cannot clear existing content');
same(['id' => $splitId, 'remark' => ''], NfcCodeService::updateRemark($splitId, ''), 'Tenant may clear the remark');
same(['id' => $splitId, 'remark' => ''], NfcCodeService::updateRemark($splitId, ''), 'Clearing a remark is idempotent');
same(100, NfcCodeService::tenantLists(['code' => 'TEN401'])['lists'][0]['activated_at'], 'Clearing preserves the binding timestamp');
same(0, NfcCodeService::tenantLists(['remark' => '100%_!'])['count'], 'Cleared content no longer matches the search');

echo "PASS NFC batch remarks, tenant and user filters, scoped edits, and binding timestamp\n";
