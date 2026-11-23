<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (! Schema::hasColumn('users', 'login_method')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('login_method')->default('SYSTEM')->after('password');
            });
        }

        if (Schema::hasColumn('users', 'login_provider')) {
            DB::table('users')->update(['login_method' => DB::raw('login_provider')]);

            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('login_provider');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (! Schema::hasColumn('users', 'login_provider')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('login_provider')->default('SYSTEM')->after('password');
            });
        }

        if (Schema::hasColumn('users', 'login_method')) {
            DB::table('users')->update(['login_provider' => DB::raw('login_method')]);

            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('login_method');
            });
        }
    }
};
