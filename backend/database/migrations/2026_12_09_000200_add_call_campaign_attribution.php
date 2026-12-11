<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('campaigns', fn(Blueprint $t) => $t->unique(['organization_id','id']));
  Schema::table('call_records', function(Blueprint $t): void {
   $t->unsignedBigInteger('campaign_id')->nullable();
   $t->foreign(['organization_id','campaign_id'])->references(['organization_id','id'])->on('campaigns');
   $t->index(['organization_id','campaign_id','started_at']);
  });
 }
 public function down(): void {
  Schema::table('call_records', function(Blueprint $t): void {$t->dropForeign(['organization_id','campaign_id']);$t->dropIndex(['organization_id','campaign_id','started_at']);$t->dropColumn('campaign_id');});
  Schema::table('campaigns', fn(Blueprint $t) => $t->dropUnique(['organization_id','id']));
 }
};
