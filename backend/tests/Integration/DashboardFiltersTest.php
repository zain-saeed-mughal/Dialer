<?php
declare(strict_types=1);
namespace Tests\Integration;
use Illuminate\Support\Facades\DB;
final class DashboardFiltersTest extends WorkspaceTestCase {
 public function test_campaign_and_date_range_scope_and_validation(): void {
  [$user,$org]=$this->member(); [, $outside]=$this->member(); $this->asMember($user);
  $this->travelTo(now('UTC')->setDate(2026,12,9)->setTime(12,0));
  $make=fn($scope,$code)=>DB::table('campaigns')->insertGetId(['organization_id'=>$scope,'code'=>$code,'name'=>$code,'kind'=>'outreach']);
  $a=$make($org->id,'A');$b=$make($org->id,'B');$foreign=$make($outside->id,'X');
  foreach ([[$a,'2026-12-08T00:00Z','inbound'],[$a,'2026-12-08T23:59Z','outbound'],[$a,'2026-12-09T00:00Z','inbound'],[$b,'2026-12-08T10:00Z','inbound'],[null,'2026-12-08T10:00Z','outbound']] as $i=>[$campaign,$at,$direction]) {
   DB::table('call_records')->insert(['organization_id'=>$org->id,'campaign_id'=>$campaign,'correlation_id'=>'filters-'.$i,'direction'=>$direction,'state'=>'completed','started_at'=>$at,'last_event_at'=>$at]);
  }
  $url='/api/v1/organizations/'.$org->id.'/overview';$dates='from=2026-12-08T00:00:00Z&to=2026-12-09T00:00:00Z';
  $this->getJson($url.'?'.$dates.'&campaign='.$a)->assertOk()->assertJsonPath('data.metrics.range_calls',2)->assertJsonPath('data.metrics.range_inbound',1)->assertJsonPath('data.metrics.range_outbound',1);
  $this->getJson($url.'?'.$dates)->assertOk()->assertJsonPath('data.metrics.range_calls',4);
  $this->getJson($url.'?'.$dates.'&campaign='.$b)->assertOk()->assertJsonPath('data.metrics.range_calls',1);
  $this->getJson($url.'?'.$dates.'&campaign='.$foreign)->assertNotFound();
  $this->getJson($url.'?campaign=bad')->assertUnprocessable();
  $this->getJson($url.'?from=2026-12-08T00:00:00Z')->assertUnprocessable();
  $this->getJson($url.'?from=2026-12-09T00:00:00Z&to=2026-12-08T00:00:00Z')->assertUnprocessable();
  $this->getJson($url.'?'.$dates.'&unexpected=1')->assertUnprocessable();
  foreach ([$a,$b] as $i=>$campaign) DB::table('call_records')->insert(['organization_id'=>$org->id,'campaign_id'=>$campaign,'correlation_id'=>'live-'.$i,'direction'=>'outbound','state'=>'active','started_at'=>now()->subMinute(),'last_event_at'=>now()]);
  $live='/api/v1/organizations/'.$org->id.'/monitoring/report?source=workspace&campaign=';
  $this->getJson($live.$a)->assertOk()->assertJsonPath('data.attempts',1)->assertJsonCount(1,'data.calls');
  $this->getJson($live.$foreign)->assertNotFound();
  $user->platform_role='agent';$user->save();$this->asMember($user);
  $this->getJson($url.'?'.$dates.'&campaign='.$a)->assertForbidden();
  $this->travelBack();
 }

 public function test_provider_campaign_attribution_is_preserved_and_rejects_foreign_campaigns(): void {
  [, $org]=$this->member(); [, $outside]=$this->member();
  $a=DB::table('campaigns')->insertGetId(['organization_id'=>$org->id,'code'=>'A','name'=>'A','kind'=>'outreach']);
  $x=DB::table('campaigns')->insertGetId(['organization_id'=>$outside->id,'code'=>'X','name'=>'X','kind'=>'outreach']);
  $event=['organization_id'=>$org->id,'event_id'=>'campaign-start','correlation_id'=>'campaign-call','leg_ref'=>'one','kind'=>'started','observed_at'=>'2026-12-09T09:00:00Z','direction'=>'outbound','campaign_id'=>$a];
  $provider=\Mockery::mock(\App\Modules\Provider\ProviderRead::class);
  $provider->shouldReceive('callEvents')->with($org->id,'complete')->andReturn([$event],[$event],[[...$event,'campaign_id'=>$x]]);
  $history=new \App\Modules\Calls\CallHistory($provider);
  $history->replay($org->id,'complete');
  self::assertSame($a,(int)DB::table('call_records')->where('organization_id',$org->id)->value('campaign_id'));
  self::assertSame(1,$history->replay($org->id,'complete')['duplicates']);
  $this->expectException(\App\Modules\Provider\ProviderUnavailable::class);
  $history->replay($org->id,'complete');
 }
}
