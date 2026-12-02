<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::connection('knowledge')->statement('CREATE SCHEMA IF NOT EXISTS knowledge');
        DB::connection('knowledge')->statement(<<<'SQL'
            CREATE TABLE knowledge.chunks (
                workspace_id bigint NOT NULL,
                source_id bigint NOT NULL,
                source_revision uuid NOT NULL,
                chunk_index integer NOT NULL,
                content text NOT NULL,
                metadata jsonb NOT NULL,
                embedding vector NOT NULL,
                PRIMARY KEY (workspace_id, source_id, source_revision, chunk_index)
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::connection('knowledge')->statement('DROP TABLE knowledge.chunks');;
    }
};
