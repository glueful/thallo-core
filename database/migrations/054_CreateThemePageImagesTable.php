<?php

declare(strict_types=1);

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;

/** The picture of a starter page is copied into a workspace's media library once, by its content. */
final class CreateThemePageImagesTable implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        // On an upgrade the first workspace may already have been adopted.
        $scoped = $schema->hasColumn('block_types', 'tenant_uuid');
        if (!$schema->hasTable('theme_page_images')) {
            $schema->createTable('theme_page_images', function ($table) use ($scoped): void {
                if ($scoped) {
                    $table->string('tenant_uuid', 12)->notNull();
                }
                $table->bigInteger('id')->primary()->autoIncrement();
                $table->string('sha256', 64)->notNull();
                $table->string('blob_uuid', 12)->notNull();
                $table->timestamp('created_at')->notNull();
                $table->unique(
                    $scoped ? ['tenant_uuid', 'sha256'] : ['sha256'],
                    'uniq_theme_page_images_sha256',
                );
            });
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropTableIfExists('theme_page_images');
    }

    public function getDescription(): string
    {
        return 'Remember which picture of a starter page is in the media library already.';
    }
}
