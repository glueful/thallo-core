<?php

declare(strict_types=1);

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;

/** One installation shares the theme files and the decision to make a version live. */
final class CreateThemeConfirmationsTable implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('theme_confirmations')) {
            $schema->createTable('theme_confirmations', function ($table): void {
                $table->string('uuid', 32)->primary();
                $table->text('theme')->notNull();
                $table->string('version', 16)->notNull();
                $table->timestamp('confirmed_at')->notNull();
            });
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropTableIfExists('theme_confirmations');
    }

    public function getDescription(): string
    {
        return 'Confirm a waiting theme version in the transaction that applies its blocks.';
    }
}
