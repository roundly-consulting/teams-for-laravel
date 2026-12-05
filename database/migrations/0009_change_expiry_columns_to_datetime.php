<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expiry and start dates as DATETIME. MySQL's TIMESTAMP ends at 2038-01-19, so a host
 * date past it failed the insert. PostgreSQL and SQLite store both types alike, so this
 * changes nothing there. Nullability is kept, and the existing indexes survive the change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_invites', function (Blueprint $table): void {
            $table->dateTime('expires_at')->change();
        });

        Schema::table('team_members', function (Blueprint $table): void {
            $table->dateTime('expires_at')->nullable()->change();
            $table->dateTime('starts_at')->nullable()->change();
        });

        Schema::table('team_join_requests', function (Blueprint $table): void {
            $table->dateTime('expires_at')->nullable()->change();
        });
    }
};
