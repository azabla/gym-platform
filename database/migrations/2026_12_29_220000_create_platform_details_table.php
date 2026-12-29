<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Who bills the gyms (ADR 0083): the platform's name, TIN, address, phone
     * and the accounts gyms pay into, in one row that full admins edit. Until
     * they do, the server's settings (config/platform.php) are used.
     *
     * Each invoice keeps the name, TIN, address and phone it was issued with.
     * Those issued before this get the server's settings of today.
     */
    public function up(): void
    {
        Schema::create('platform_details', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('name');
            $table->string('tin', 10)->nullable();
            $table->string('address')->nullable();
            $table->string('phone', 30)->nullable();
            $table->jsonb('pay_to');
            $table->timestamps();
        });

        // There is one platform.
        DB::statement('ALTER TABLE platform_details ADD CONSTRAINT platform_details_one_row CHECK (id = 1)');

        Schema::table('gym_invoices', function (Blueprint $table) {
            $table->string('from_name')->nullable();
            $table->string('from_tin')->nullable();
            $table->string('from_address')->nullable();
            $table->string('from_phone')->nullable();
        });

        DB::table('gym_invoices')->update([
            'from_name' => config('platform.name') ?? 'Gym Platform',
            'from_tin' => config('platform.tin'),
            'from_address' => config('platform.address'),
            'from_phone' => config('platform.phone'),
        ]);

        Schema::table('gym_invoices', function (Blueprint $table) {
            $table->string('from_name')->nullable(false)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gym_invoices', function (Blueprint $table) {
            $table->dropColumn(['from_name', 'from_tin', 'from_address', 'from_phone']);
        });

        Schema::dropIfExists('platform_details');
    }
};
