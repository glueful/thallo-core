<?php

declare(strict_types=1);

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;

/**
 * The searches for blocks that a change of theme would hide ({@see \Thallo\Core\Content\Blocks\Loss\SearchRepository}):
 * a row lives an hour and belongs to one user. Install-wide, never tenant-scoped: one change can reach
 * several workspaces, and the commands that make one run in none. `state` has ids and marks, no content.
 */
final class CreateBlockSearchesTable implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('block_searches')) {
            return;
        }
        $schema->createTable('block_searches', function ($table): void {
            $table->string('uuid', 12)->primary();
            $table->string('user_uuid', 64);
            $table->text('about');
            $table->json('state');
            $table->timestamp('created_at');
            $table->index('created_at');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropTableIfExists('block_searches');
    }

    public function getDescription(): string
    {
        return 'Create block_searches (what a change of theme would hide, looked for in steps).';
    }
}
