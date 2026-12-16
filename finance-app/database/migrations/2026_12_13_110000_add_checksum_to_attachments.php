<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The SHA-256 of a supporting document when it was uploaded, checked again
 * on every download (App\Http\Controllers\AttachmentController). Null for
 * documents stored before it was kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->char('sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropColumn('sha256');
        });
    }
};
