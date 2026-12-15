<?php

declare(strict_types=1);

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;

final class CreateThemeBlockTables implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        // On an upgrade the first workspace may already have been adopted.
        $scoped = $schema->hasColumn('block_types', 'tenant_uuid');
        if (!$schema->hasTable('theme_blocks')) {
            $schema->createTable('theme_blocks', function ($table) use ($scoped): void {
                if ($scoped) {
                    $table->string('tenant_uuid', 12)->notNull();
                }
                $table->bigInteger('id')->primary()->autoIncrement();
                $table->string('theme', 64)->notNull();
                $table->string('slug', 64)->notNull();
                $table->boolean('introduced')->notNull();
                $table->json('original')->notNull();
                $table->json('applied')->notNull();
                $table->timestamp('applied_at')->notNull();
                $table->boolean('declined')->default(false)->notNull();
                $table->unique(
                    $scoped ? ['tenant_uuid', 'theme', 'slug'] : ['theme', 'slug'],
                    'uniq_theme_blocks_theme_slug',
                );
                $table->index('slug');
            });
        }
        if (!$schema->hasTable('theme_block_shapes')) {
            $schema->createTable('theme_block_shapes', function ($table) use ($scoped): void {
                if ($scoped) {
                    $table->string('tenant_uuid', 12)->notNull();
                }
                $table->bigInteger('id')->primary()->autoIncrement();
                $table->string('slug', 64)->notNull();
                $table->json('shape')->notNull();
                $table->json('set_by')->notNull();
                $table->unique(
                    $scoped ? ['tenant_uuid', 'slug'] : ['slug'],
                    'uniq_theme_block_shapes_slug',
                );
            });
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropTableIfExists('theme_block_shapes');
        $schema->dropTableIfExists('theme_blocks');
    }

    public function getDescription(): string
    {
        return 'Remember the blocks each theme brought and which parts the site has changed.';
    }
}
