<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'personal_access_tokens_tokenable_type_tokenable_id_index';

    /**
     * Existing installs created tokenable_id as BIGINT UNSIGNED via
     * $table->morphs('tokenable'), but users (and other models) use string
     * primary keys such as "usr_super". Sanctum token creation then fails
     * with SQLSTATE[HY000] 1366, so logins return 500. Convert to VARCHAR.
     */
    public function up(): void
    {
        $type = Schema::getColumnType('personal_access_tokens', 'tokenable_id');

        if (in_array($type, ['string', 'varchar', 'char'], true)) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('tokenable_id', 64)->change();
            $table->index(['tokenable_type', 'tokenable_id']);
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('tokenable_id')->change();
            $table->index(['tokenable_type', 'tokenable_id']);
        });
    }
};
