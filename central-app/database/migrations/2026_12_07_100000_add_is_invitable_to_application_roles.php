<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Roles an application gives out itself (petrol's Attendant, made from the
 * station's staff page) are not offered on the workspace's Invitations page.
 * From the catalog's optional role "invitable" (default true).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_roles', function (Blueprint $table) {
            $table->boolean('is_invitable')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('application_roles', function (Blueprint $table) {
            $table->dropColumn('is_invitable');
        });
    }
};
