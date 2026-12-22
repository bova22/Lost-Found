<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('districts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('metro_stations', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 100)->unique();
            $table->string('line', 32);
            $table->foreignId('district_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['is_active', 'sort_order']);
            $table->index(['line', 'sort_order']);
        });

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('district_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('metro_station_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('type', ['lost', 'found']);
            $table->enum('status', ['draft', 'published', 'closed', 'hidden'])->default('draft');
            $table->string('title', 150);
            $table->text('description');
            $table->string('brand', 100)->nullable();
            $table->string('color', 100)->nullable();
            $table->text('distinctive_features')->nullable();
            $table->string('location_text', 255);
            $table->date('event_date');
            // A date/time supplied by the user is local Europe/Minsk; audit timestamps are UTC.
            $table->time('event_time_from')->nullable();
            $table->time('event_time_to')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->enum('contact_method', ['email', 'phone', 'telegram']);
            $table->enum('resolution', ['returned', 'owner_found', 'not_found', 'other'])->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'type', 'published_at'], 'items_catalog_index');
            $table->index(['category_id', 'status', 'type'], 'items_category_status_type_index');
            $table->index(['district_id', 'event_date'], 'items_district_event_date_index');
            $table->index(['metro_station_id', 'event_date'], 'items_metro_event_date_index');
            $table->index(['user_id', 'status', 'created_at'], 'items_owner_status_created_index');
            $table->index(['category_id', 'status', 'type', 'event_date'], 'items_matching_window_index');
            $table->index('deleted_at');

            if (Schema::getConnection()->getDriverName() === 'mysql') {
                $table->fullText(['title', 'description', 'brand', 'distinctive_features'], 'items_search_fulltext');
            }
        });

        Schema::create('item_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->string('disk', 64)->default('item_photos');
            $table->string('path', 255);
            $table->string('mime_type', 64)->default('image/webp');
            $table->unsignedInteger('size_bytes');
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->unsignedTinyInteger('sort_order')->default(0);
            $table->boolean('is_cover')->default(false);
            $table->timestamps();
            $table->unique(['disk', 'path'], 'item_photos_disk_path_unique');
            $table->index(['item_id', 'sort_order', 'id'], 'item_photos_order_index');
        });

        Schema::create('matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('candidate_item_id')->constrained('items')->restrictOnDelete();
            $table->decimal('score', 5, 2);
            $table->string('level', 16);
            $table->json('reasons_json');
            $table->json('breakdown');
            $table->unsignedInteger('date_difference');
            $table->string('algorithm_version', 32);
            $table->string('matching_fingerprint', 64)->nullable();
            $table->timestamp('calculated_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();
            $table->unique(['source_item_id', 'candidate_item_id'], 'matches_directed_pair_unique');
            $table->index(['source_item_id', 'score'], 'matches_source_score_index');
            $table->index(['source_item_id', 'dismissed_at', 'score'], 'matches_active_source_index');
            $table->index(['candidate_item_id', 'dismissed_at'], 'matches_candidate_index');
        });

        Schema::create('responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->foreignId('responder_id')->constrained('users')->restrictOnDelete();
            $table->string('message', 1000);
            $table->enum('status', ['new', 'viewed', 'accepted', 'rejected'])->default('new');
            // NULLs do not collide in a unique index: rejected history permits a new response.
            $table->unsignedTinyInteger('active_marker')->nullable()->storedAs("CASE WHEN status IN ('new', 'viewed', 'accepted') THEN 1 ELSE NULL END");
            $table->timestamps();
            $table->unique(['item_id', 'responder_id', 'active_marker'], 'responses_one_active_unique');
            $table->index(['item_id', 'status', 'created_at'], 'responses_incoming_index');
            $table->index(['responder_id', 'status', 'created_at'], 'responses_outgoing_index');
        });

        Schema::create('favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'item_id'], 'favorites_user_item_unique');
            $table->index(['user_id', 'created_at'], 'favorites_owner_created_index');
        });

        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->restrictOnDelete();
            $table->enum('reason', ['spam', 'fraud', 'inappropriate', 'personal_data', 'other']);
            $table->string('comment', 1000)->nullable();
            $table->enum('status', ['open', 'resolved', 'dismissed'])->default('open');
            $table->foreignId('moderator_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('moderator_note', 1000)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedTinyInteger('open_marker')->nullable()->storedAs("CASE WHEN status = 'open' THEN 1 ELSE NULL END");
            $table->timestamps();
            $table->unique(['item_id', 'reporter_id', 'open_marker'], 'reports_one_open_unique');
            $table->index(['status', 'created_at'], 'reports_status_created_index');
            $table->index(['item_id', 'status'], 'reports_item_status_index');
            $table->index(['reporter_id', 'created_at'], 'reports_reporter_created_index');
        });

        Schema::create('moderation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moderator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->foreignId('report_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 64);
            $table->json('details_json');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['moderator_id', 'created_at'], 'moderation_logs_moderator_created_index');
            $table->index(['item_id', 'created_at'], 'moderation_logs_item_created_index');
            $table->index('created_at');
        });

        $this->addCheck('items', 'items_location_required',
            'district_id IS NOT NULL OR metro_station_id IS NOT NULL',
            'NEW.district_id IS NOT NULL OR NEW.metro_station_id IS NOT NULL');
        $this->addCheck('items', 'items_time_order',
            'event_time_from IS NULL OR event_time_to IS NULL OR event_time_to >= event_time_from',
            'NEW.event_time_from IS NULL OR NEW.event_time_to IS NULL OR NEW.event_time_to >= NEW.event_time_from');
        $this->addCheck('items', 'items_latitude_range',
            'latitude IS NULL OR latitude BETWEEN -90 AND 90',
            'NEW.latitude IS NULL OR NEW.latitude BETWEEN -90 AND 90');
        $this->addCheck('items', 'items_longitude_range',
            'longitude IS NULL OR longitude BETWEEN -180 AND 180',
            'NEW.longitude IS NULL OR NEW.longitude BETWEEN -180 AND 180');
        $this->addCheck('items', 'items_description_length',
            'CHAR_LENGTH(description) <= 5000', 'length(NEW.description) <= 5000');
        $this->addCheck('items', 'items_features_length',
            'distinctive_features IS NULL OR CHAR_LENGTH(distinctive_features) <= 1000',
            'NEW.distinctive_features IS NULL OR length(NEW.distinctive_features) <= 1000');
        $this->addCheck('item_photos', 'item_photos_dimensions',
            'width BETWEEN 1 AND 1600 AND height BETWEEN 1 AND 1600 AND size_bytes > 0',
            'NEW.width BETWEEN 1 AND 1600 AND NEW.height BETWEEN 1 AND 1600 AND NEW.size_bytes > 0');
        $this->addCheck('matches', 'matches_score_range',
            'score BETWEEN 0 AND 100', 'NEW.score BETWEEN 0 AND 100');
        $this->addCheck('matches', 'matches_not_self',
            'source_item_id <> candidate_item_id', 'NEW.source_item_id <> NEW.candidate_item_id');
        $this->addCheck('responses', 'responses_message_length',
            'CHAR_LENGTH(message) <= 1000', 'length(NEW.message) <= 1000');
        $this->addCheck('reports', 'reports_comment_length',
            'comment IS NULL OR CHAR_LENGTH(comment) <= 1000',
            'NEW.comment IS NULL OR length(NEW.comment) <= 1000');
    }

    /** SQLite cannot ALTER ADD CHECK, so equivalent INSERT/UPDATE guards are used. */
    private function addCheck(string $table, string $name, string $mysql, string $sqlite): void
    {
        $connection = Schema::getConnection();
        if ($connection->getDriverName() === 'mysql') {
            $connection->statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$mysql})");
        } elseif ($connection->getDriverName() === 'sqlite') {
            foreach (['INSERT' => 'insert', 'UPDATE' => 'update'] as $event => $suffix) {
                $connection->statement("CREATE TRIGGER \"{$name}_{$suffix}\" BEFORE {$event} ON \"{$table}\" FOR EACH ROW WHEN NOT ({$sqlite}) BEGIN SELECT RAISE(ABORT, '{$name}'); END");
            }
        }
    }

    public function down(): void
    {
        foreach (['moderation_logs', 'reports', 'favorites', 'responses', 'matches', 'item_photos', 'items', 'metro_stations', 'districts', 'categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
