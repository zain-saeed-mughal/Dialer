<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class ReferenceWorkflowTest extends WorkspaceTestCase
{
    public function test_pcm_upload_soundboard_order_version_and_scope(): void
    {
        [$actor,$org] = $this->member();
        [$outsider,$foreign] = $this->member();
        $this->asMember($actor);
        $base='/api/v1/organizations/'.$org->id;
        $clip=$this->postJson($base.'/configuration/audio-library',['name'=>'Synthetic tone','fields'=>['asset_ref'=>'lab-tone','purpose'=>'Soundboard']])->assertCreated()->json('data.id');
        $board=$this->postJson($base.'/configuration/soundboards',['name'=>'Training board','fields'=>['description'=>'Local test','columns'=>2]])->assertCreated()->json('data.id');
        $clipUrl=$base.'/audio-library/'.$clip.'/clip';
        $slotsUrl=$base.'/soundboards/'.$board.'/slots';
        $this->getJson($clipUrl)->assertOk()->assertJsonPath('data.audio',null);
        $this->putJson($clipUrl,['expected_version'=>1,'audio'=>base64_encode('invalid')])->assertUnprocessable();
        $samples=str_repeat(chr(128),80);
        $pcm='WAVEfmt '.pack('VvvVVvv',16,1,1,8000,8000,1,8).'data'.pack('V',strlen($samples)).$samples;
        $audio=base64_encode('RIFF'.pack('V',strlen($pcm)).$pcm);
        $this->putJson($clipUrl,['expected_version'=>1,'audio'=>$audio])->assertOk()->assertJsonPath('data.audio',$audio)->assertJsonPath('data.version',2);
        $this->putJson($clipUrl,['expected_version'=>1,'audio'=>$audio])->assertConflict();
        $this->putJson($slotsUrl,['expected_version'=>1,'clip_ids'=>[$clip]])->assertOk()->assertJsonPath('data.clip_ids',[$clip]);
        $this->getJson($slotsUrl)->assertOk()->assertJsonPath('data.available.0.name','Synthetic tone');
        $this->asMember($outsider);
        $this->getJson($clipUrl)->assertNotFound();
        $this->getJson('/api/v1/organizations/'.$foreign->id.'/audio-library/'.$clip.'/clip')->assertNotFound();
        $this->asMember($actor);
        $this->deleteJson($base.'/configuration/audio-library/'.$clip,['expected_version'=>2])->assertOk();
        $this->getJson($slotsUrl)->assertOk()->assertJsonCount(0,'data.clip_ids');
    }

    public function test_report_replays_use_named_local_events_and_check_membership(): void
    {
        [$actor,$org] = $this->member();
        [$other] = $this->member();
        $this->asMember($actor);
        $url = '/api/v1/organizations/'.$org->id.'/reports/rehearsal';
        foreach (\App\Modules\Reports\ReportRehearsal::REPORTS as $report) {
            $result = $this->postJson($url,['report'=>$report,'scenario'=>'service-desk'])->assertOk()
                ->assertJsonPath('data.source','mock-report-replay')->json('data');
            self::assertNotEmpty($result['rows']);
            foreach ($result['rows'] as $row) {
                self::assertCount(count($result['columns']),$row);
            }
        }
        $request = ['report'=>'Inbound SLA','scenario'=>'service-desk'];
        $this->postJson($url,$request)->assertJsonPath('data.rows.0',['Support',2,1,1,50]);
        $this->postJson($url,[...$request,'scenario'=>'empty'])->assertOk()->assertJsonCount(0,'data.rows');
        $this->postJson($url,[...$request,'scenario'=>'external'])->assertUnprocessable();
        $this->postJson($url,['report'=>'Transfer Performance','scenario'=>'service-desk','group'=>'amd'])
            ->assertOk()->assertJsonPath('data.columns.0','AMD result');
        $this->postJson($url,['report'=>'Caller ID Sources','scenario'=>'service-desk'])
            ->assertOk()->assertJsonPath('data.columns.2','Calls')->assertJsonCount(2,'data.rows');
        $this->asMember($other);
        $this->postJson($url,$request)->assertNotFound();
    }

    public function test_lead_search_combines_private_filters_and_vendor_fields_are_optional(): void
    {
        [$actor,$org] = $this->member();
        $this->asMember($actor);
        $base = '/api/v1/organizations/'.$org->id;
        $list = $this->postJson($base.'/lead-lists', ['name'=>'Synthetic list','fields'=>['first_name','city']])->assertCreated()->json('data.id');
        $id = $this->postJson($base.'/lead-lists/'.$list.'/records',['subject_ref'=>'sub_demo','provenance'=>'lab','attributes'=>['first_name'=>'Alex','city'=>'Testville']])->assertCreated()->json('data.id');
        $this->postJson($base.'/lead-search',['lead_id'=>$id,'first_name'=>'al','city'=>'TEST'])->assertOk()->assertJsonCount(1,'data');
        $this->postJson($base.'/lead-search',['lead_id'=>$id,'city'=>'elsewhere'])->assertOk()->assertJsonCount(0,'data');
        $this->postJson($base.'/lead-search',[])->assertUnprocessable();
        $vendor = ['name'=>'Fixture vendor','fields'=>['cost'=>0,'status'=>'active','email'=>'desk@example.test']];
        $this->postJson($base.'/configuration/lead-vendors',$vendor)->assertCreated()->assertJsonPath('data.fields.email','desk@example.test');
        $vendor['fields']['email']='invalid';
        $this->postJson($base.'/configuration/lead-vendors',$vendor)->assertUnprocessable();
    }

    public function test_workspace_search_details_and_hopper_respect_organization_access(): void
    {
        [$owner,$organization] = $this->member();
        [$outsider,$other] = $this->member();
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$organization->id;
        $list = $this->postJson($base.'/lead-lists',[
            'name'=>'Search fixtures','fields'=>['first_name','phone_number','city','notes'],
        ])->assertCreated()->json('data.id');
        $records = $base.'/lead-lists/'.$list.'/records';
        $lead = $this->postJson($records,[
            'subject_ref'=>'sub_demo_workspace','provenance'=>'lab','attributes'=>[
                'first_name'=>'Alex','phone_number'=>'+1 (202) 555-0110','city'=>'Testville','notes'=>'Synthetic notes',
            ],
        ])->assertCreated()->json('data.id');
        $this->postJson($base.'/lead-search',['lead_id'=>$lead])->assertOk()->assertJsonMissingPath('data.0.workspace');
        $search = ['view'=>'workspace','phone_number'=>'202.555.0110','city'=>'test'];
        $this->postJson($base.'/lead-search',$search)->assertOk()->assertJsonCount(1,'data')
            ->assertJsonPath('data.0.workspace.list_id',$list)->assertJsonPath('data.0.workspace.contact.first_name','Alex')
            ->assertJsonPath('data.0.workspace.calls',0)->assertJsonMissingPath('data.0.workspace.contact.notes');
        $details = $records.'/'.$lead;
        $this->getJson($details)->assertOk()->assertJsonPath('data.custom_data.notes','Synthetic notes')
            ->assertJsonPath('data.edits.0.actor_id',$owner->id);
        $this->postJson($base.'/compliance/suppressions/import',['subjects'=>['sub_demo_workspace']])->assertOk();
        $this->getJson($details)->assertOk()->assertJsonPath('data.workspace.status','Suppressed');
        $campaign = $this->postJson($base.'/campaigns',[
            'name'=>'Search desk','kind'=>'service','code'=>'SEARCH','provider_key'=>'service-desk',
        ])->assertCreated()->json('data.id');
        $hopper = $base.'/lead-search/hopper';
        $this->getJson($hopper)->assertOk()->assertJsonPath('data.source','synthetic')
            ->assertJsonPath('data.campaigns.0.id',$campaign)->assertJsonPath('data.entries.0.subject','sub_front_desk');
        $this->asMember($outsider);
        $this->getJson($details)->assertNotFound();
        $this->postJson($base.'/lead-search',$search)->assertNotFound();
        $this->getJson($hopper)->assertNotFound();
        $this->getJson('/api/v1/organizations/'.$other->id.'/lead-search/hopper')->assertOk()->assertJsonCount(0,'data.entries');
        DB::table('organization_memberships')->insert(['organization_id'=>$organization->id,'user_id'=>$outsider->id,'role'=>'viewer']);
        $this->asMember($owner);
        $this->postJson($base.'/access-roles',[
            'name'=>'Search only','grants'=>['leads.read'],'members'=>[$outsider->id],'groups'=>[],
        ])->assertCreated();
        $this->asMember($outsider);
        $this->getJson($details)->assertOk()->assertJsonPath('data.workspace.status',null)
            ->assertJsonPath('data.consents',null)->assertJsonPath('data.call_history',null);
        $this->getJson($hopper)->assertForbidden();
    }

    public function test_timesheet_splits_closed_intervals_at_local_midnight_and_checks_scope(): void
    {
        [$actor, $org] = $this->member();
        [$other, $outside] = $this->member();
        foreach ([$org, $outside] as $scope) {
            $id = DB::table('agent_registrations')->insertGetId(['organization_id' => $scope->id, 'name' => 'Synthetic operator', 'provider_id' => 'fixture-operator']);
            foreach ([['connected', '18:50'], ['paused', '19:10'], ['available', '19:15']] as [$state, $time]) {
                DB::table('agent_observation_events')->insert(['agent_id' => $id, 'event_id' => $state, 'state' => $state, 'observed_at' => '2026-12-01T'.$time.':00Z']);
            }
        }
        $url = '/api/v1/organizations/'.$org->id.'/reports/agent-time';
        $range = ['from' => '2026-12-01', 'to' => '2026-12-02', 'timezone' => 'Asia/Karachi', 'per_page' => 1];
        $this->asMember($actor);
        $this->postJson($url, $range)->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.rows.0.day', '2026-12-02')
            ->assertJsonPath('data.rows.0.talk_seconds', 600)->assertJsonPath('data.rows.0.pause_seconds', 300)->assertJsonPath('data.rows.0.wait_seconds', 0);
        $this->postJson($url, $range + ['page' => 2])->assertOk()->assertJsonPath('data.rows.0.observed_seconds', 600);
        $total=$this->postJson($url,$range+['period_total'=>true])->assertOk()->assertJsonPath('data.total',1)
            ->assertJsonPath('data.rows.0.day',null)->assertJsonPath('data.rows.0.observed_seconds',1500)
            ->assertJsonPath('data.rows.0.first_observed','2026-12-01T18:50:00Z')->json('data.rows.0.agent_id');
        $this->postJson($url,$range+['agent_id'=>$total])->assertOk()->assertJsonPath('data.total',2);
        $this->postJson($url, [...$range, 'to' => '2027-01-03'])->assertUnprocessable();
        $this->asMember($other);
        $this->postJson($url, $range)->assertNotFound();
    }

    public function test_campaign_options_are_scoped_versioned_and_readable_to_reviewers(): void
    {
        [$actor, $org] = $this->member();
        [, $outside] = $this->member();
        $this->asMember($actor);
        $url = '/api/v1/organizations/'.$org->id.'/campaigns';
        $outsideTrunk = DB::table('carrier_assets')->insertGetId(['organization_id' => $outside->id, 'code' => 'OUT', 'name' => 'Outside', 'kind' => 'carrier']);
        $campaign = ['name' => 'Desk', 'code' => 'DESK', 'kind' => 'service'];
        $this->postJson($url, $campaign + ['options' => ['manual_trunk' => $outsideTrunk]])->assertUnprocessable();
        $this->postJson('/api/v1/organizations/'.$outside->id.'/campaigns',$campaign+['options'=>['manual_trunk'=>$outsideTrunk]])->assertNotFound();
        $this->postJson($url, $campaign + ['options' => ['bypass_consent' => true]])->assertUnprocessable();
        $options = ['description' => 'Local test', 'classify_answer' => true, 'transfer_ring' => 40, 'record' => 'Never'];
        $id = $this->postJson($url, $campaign + ['options' => $options])->assertCreated()->json('data.id');
        $versions = $url.'/'.$id.'/versions';
        $this->getJson($versions)->assertOk()->assertJsonPath('data.0.options.classify_answer', true)->assertJsonPath('data.0.review_state', 'draft');
        $this->postJson($versions, ['desired_state' => 'paused', 'rollback_plan' => 'Keep old profile', 'options' => ['manual_ring' => 500]])->assertUnprocessable();
        $this->postJson($versions, ['desired_state' => 'paused', 'rollback_plan' => 'Keep old profile', 'options' => ['manual_ring' => 30]])->assertCreated()->assertJsonPath('data.version', 2)->assertJsonPath('data.options.manual_ring', 30);
        self::assertEquals($options, $this->getJson($versions)->assertOk()->json('data.1.options'));
        $edit = ['name'=>'Review desk','expected_revision'=>2,'options'=>['dial_mode'=>'Blended','requested_status'=>'Active','dial_level'=>1.5]];
        $this->patchJson($url.'/'.$id, $edit)->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.configuration.revision',3)
            ->assertJsonPath('data.0.configuration.options.dial_level',1.5)->assertJsonPath('data.0.configuration.published_state',null);
        $this->getJson($versions)->assertOk()->assertJsonPath('data.0.desired_state','active')->assertJsonPath('data.0.review_state','draft');
        $this->patchJson($url.'/'.$id, ['name'=>'Stale'] + $edit)->assertConflict();
        $this->patchJson($url.'/'.$id, ['name'=>'Missing revision','options'=>[]])->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.name','Review desk')->assertJsonPath('data.0.configuration.revision',3);
        $this->patchJson($url.'/'.$id,['provider_key'=>'service-desk'])->assertOk();
        $this->getJson($url.'/'.$id.'/comparison')->assertOk()->assertJsonPath('data.operations.metrics.in_hopper',4)
            ->assertJsonPath('data.operations.hopper.0.status','Ready');
        $badQueue = DB::table('inbound_destinations')->insertGetId(['organization_id'=>$outside->id,'name'=>'Outside desk','code'=>'OUT','kind'=>'queue','status'=>'approved']);
        $this->patchJson($url.'/'.$id,['expected_revision'=>3,'options'=>['offered_queues'=>[$badQueue]]])->assertUnprocessable();
        $this->patchJson($url.'/'.$id,['expected_revision'=>3,'options'=>['press_digits'=>'12A']])->assertUnprocessable();
        $branch = $this->postJson('/api/v1/organizations/'.$org->id.'/branches',['name'=>'Support'])->assertCreated()->json('data.id');
        $team = $this->postJson('/api/v1/organizations/'.$org->id.'/teams',['name'=>'Operators','branch_id'=>$branch])->assertCreated()->json('data.id');
        $this->patchJson($url.'/'.$id,['expected_revision'=>3,'options'=>['team_ids'=>[$team,$team]]])->assertUnprocessable();
        $this->patchJson($url.'/'.$id,['expected_revision'=>3,'options'=>['team_ids'=>[$team],'press_digits'=>'1,2']])->assertOk();
        $this->getJson($versions)->assertOk()->assertJsonPath('data.0.options.team_ids.0',$team);
    }

    public function test_dashboard_counts_calls_once_and_excludes_unanswered_talk_time(): void
    {
        [$user,$org] = $this->member();
        [, $outside] = $this->member();
        $this->asMember($user);
        $this->travelTo(now('UTC')->setDate(2026,12,3)->setTime(12,0));
        foreach ([[$org, true], [$org, false], [$outside, true]] as $i => [$scope, $answered]) {
            $id = DB::table('call_records')->insertGetId(['organization_id'=>$scope->id,'correlation_id'=>'test-'.$i,'state'=>'completed','leg_count'=>1,'direction'=>'inbound','started_at'=>'2026-12-03T09:00Z','last_event_at'=>'2026-12-03T09:05Z']);
            DB::table('call_legs')->insert(['call_id'=>$id,'leg_ref'=>'fixture','state'=>'ended','answered_at'=>$answered?'2026-12-03T09:02Z':null,'ended_at'=>'2026-12-03T09:05Z']);
        }
        $this->getJson('/api/v1/organizations/'.$org->id.'/overview')->assertOk()
            ->assertJsonPath('data.metrics.inbound_observations',2)->assertJsonPath('data.metrics.outbound_simulations',0)
            ->assertJsonPath('data.metrics.published_campaigns',0)
            ->assertJsonPath('data.metrics.inbound_today',2)->assertJsonPath('data.metrics.outbound_today',0)
            ->assertJsonPath('data.metrics.calls_today',2)->assertJsonPath('data.metrics.calls_this_month',2)
            ->assertJsonPath('data.metrics.average_talk_seconds',180)->assertJsonCount(2,'data.recent_calls')
            ->assertJsonPath('data.recent_calls.0.direction','inbound')->assertJsonPath('data.recent_calls.0.talk_seconds',null);
        foreach (['2026-12-03T10:00Z', '2026-12-02T10:00Z', '2026-12-04T10:00Z'] as $i => $started) {
            DB::table('call_records')->insert(['organization_id'=>$org->id,'correlation_id'=>'outbound-'.$i,'state'=>'completed','leg_count'=>1,'direction'=>'outbound','started_at'=>$started,'last_event_at'=>$started]);
        }
        $this->getJson('/api/v1/organizations/'.$org->id.'/overview')->assertOk()
            ->assertJsonPath('data.metrics.inbound_today',2)->assertJsonPath('data.metrics.outbound_today',1)
            ->assertJsonPath('data.metrics.calls_today',3);
        $this->travelBack();
    }
}
