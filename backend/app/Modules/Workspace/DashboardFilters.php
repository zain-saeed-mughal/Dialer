<?php
declare(strict_types=1);
namespace App\Modules\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
final class DashboardFilters {
 public static function campaign(Request $request, int $organization): ?int {
  if (!$request->filled('campaign')) return null;
  abort_unless($request->user()->hasPermission('campaigns.read', $organization),403);
  $id=(int)$request->input('campaign');
  abort_unless(DB::table('campaigns')->where('organization_id',$organization)->where('id',$id)->exists(),404);
  return $id;
 }
}
