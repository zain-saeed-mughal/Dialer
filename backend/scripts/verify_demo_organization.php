<?php

declare(strict_types=1);

use App\Modules\Identity\OrganizationRole;
use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$user = User::query()->where('email', 'superadmin@dialer.test')->where('active', true)->firstOrFail();
$visible = Organization::visibleTo($user)->get();
$demo = $visible->first(fn (object $row): bool => $row->name === 'Dialvora Demo');

if (!$demo || (int) $demo->id !== 1 || $demo->role !== 'owner') {
    throw new RuntimeException('The Super Admin cannot resolve the expected owner workspace.');
}

$organizationId = (int) $demo->id;
$permissionLimit = OrganizationRole::limit($user, $organizationId);
$settings = Illuminate\Support\Facades\DB::table('organization_settings_versions')
    ->where('organization_id', $organizationId)
    ->orderByDesc('version')
    ->first();

if (!$settings || $settings->timezone !== 'Asia/Karachi' || $settings->week_start !== 'Monday') {
    throw new RuntimeException('Dialvora Demo settings are missing or incorrect.');
}

$required = [
    'organizations.manage', 'agents.manage', 'leads.manage', 'campaigns.manage',
    'inbound.manage', 'calls.manage', 'recordings.manage', 'monitoring.manage',
    'reports.manage', 'settings.manage', 'softphone.read',
];
$permissions = $user->permissions();
$missing = array_values(array_filter($required, fn (string $permission): bool => !in_array($permission, $permissions, true)));

if ($missing !== []) {
    throw new RuntimeException('Missing Super Admin grants: ' . implode(', ', $missing));
}

echo json_encode([
    'visible_organizations' => $visible->count(),
    'organization_id' => $organizationId,
    'organization_name' => $demo->name,
    'membership_role' => $demo->role,
    'organization_permission_limit' => $permissionLimit,
    'timezone' => $settings->timezone,
    'week_start' => $settings->week_start,
    'platform_role' => $user->platform_role,
    'required_permissions_present' => true,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
