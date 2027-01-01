<?php

use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

return new class extends Migration {
    public function up()
    {
        Schema::create('renick_matomo_page_fetches', function (Blueprint $table) {
            $table->increments('id');
            $table->string('period', 20)->unique();
            $table->string('source', 40)->nullable();
            // Days as text, because they are days of the Matomo website and belong to no timezone here
            $table->string('date_from', 10)->nullable();
            $table->string('date_to', 10)->nullable();
            $table->unsignedInteger('pages')->default(0);
            $table->dateTime('fetched_at')->nullable();
            $table->dateTime('tried_at')->nullable();
            $table->string('error', 40)->nullable();
        });

        Schema::create('renick_matomo_page_numbers', function (Blueprint $table) {
            $table->increments('id');
            $table->string('period', 20)->index('renick_matomo_numbers_period');
            // Not unique together with the path: MariaDB takes "a.com" and "á.com" for the same text, PHP does not
            $table->string('host', 190);
            $table->string('path_hash', 40);
            // For the last 30 days the whole address as Matomo has it, for the report link
            $table->text('path');
            $table->unsignedBigInteger('views');
            $table->unsignedBigInteger('visits');
            $table->index(['path_hash', 'period'], 'renick_matomo_numbers_page');
        });
    }

    public function down()
    {
        Schema::dropIfExists('renick_matomo_page_numbers');
        Schema::dropIfExists('renick_matomo_page_fetches');
    }
};
