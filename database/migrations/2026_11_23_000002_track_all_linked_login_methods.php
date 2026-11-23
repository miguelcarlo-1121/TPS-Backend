<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const METHODS = ['SYSTEM', 'GOOGLE', 'FACEBOOK'];

    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $hadLoginMethods = Schema::hasColumn('users', 'login_methods');
        if (! $hadLoginMethods) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('login_methods')->default('SYSTEM')->after('password');
            });
        }

        $columns = ['id'];
        foreach (['login_methods', 'login_method', 'login_provider', 'google_id', 'facebook_id'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                $columns[] = $column;
            }
        }

        DB::table('users')->select($columns)->chunkById(500, function ($users) use ($hadLoginMethods): void {
            foreach ($users as $user) {
                $methods = [];

                foreach (['login_methods', 'login_method', 'login_provider'] as $column) {
                    if (($column !== 'login_methods' || $hadLoginMethods) && ! empty($user->{$column})) {
                        $methods = array_merge($methods, explode(',', $user->{$column}));
                    }
                }

                if (! empty($user->google_id)) {
                    $methods[] = 'GOOGLE';
                }

                if (! empty($user->facebook_id)) {
                    $methods[] = 'FACEBOOK';
                }

                $methods = array_values(array_intersect(
                    self::METHODS,
                    array_unique(array_map('trim', $methods))
                ));

                if ($methods === []) {
                    $methods = ['SYSTEM'];
                }

                DB::table('users')->where('id', $user->id)->update([
                    'login_methods' => implode(',', $methods),
                ]);
            }
        });

        $oldColumns = array_values(array_filter(
            ['login_method', 'login_provider'],
            fn (string $column): bool => Schema::hasColumn('users', $column)
        ));

        if ($oldColumns !== []) {
            Schema::table('users', function (Blueprint $table) use ($oldColumns) {
                $table->dropColumn($oldColumns);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'login_methods')) {
            return;
        }

        if (! Schema::hasColumn('users', 'login_method')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('login_method')->default('SYSTEM')->after('password');
            });
        }

        DB::table('users')->select(['id', 'login_methods'])->chunkById(500, function ($users): void {
            foreach ($users as $user) {
                $methods = array_values(array_intersect(
                    self::METHODS,
                    array_map('trim', explode(',', (string) $user->login_methods))
                ));

                DB::table('users')->where('id', $user->id)->update([
                    'login_method' => $methods[0] ?? 'SYSTEM',
                ]);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('login_methods');
        });
    }
};
