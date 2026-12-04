<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddProcessingToUploadsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('uploads', function (Blueprint $table) {
            $table->unsignedBigInteger('original_id')->nullable()->after('thumbnail_id');
            $table->foreign('original_id')->references('id')->on('uploads')->onDelete('set null');

            $table->string('status', 20)->nullable()->index();
            $table->json('processing')->nullable();
            $table->json('metadata')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        try {
            Schema::table('uploads', function (Blueprint $table) use ($sqlite) {
                // SQLite keeps foreign keys only in CREATE TABLE, so there is none to drop there.
                if (! $sqlite) {
                    $table->dropForeign(['original_id']);
                }

                $table->dropIndex(['status']);
                $table->dropColumn(['original_id', 'status', 'processing', 'metadata']);
            });
        } catch (\Throwable $e) {
            // Older Laravel releases drop SQLite columns only through doctrine/dbal and
            // fail (LogicException, or Error when dbal is missing) before running any statement. The nullable columns then stay; rolling
            // back the uploads table removes them.
            if (! $sqlite) {
                throw $e;
            }
        }
    }
}
