<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Services;

use Illuminate\Database\Eloquent\Collection;
use Modules\IvrMenus\Models\IvrMenu;

/**
 * Service interface for IVR menu CRUD operations.
 */
interface IvrMenuServiceInterface
{
    /**
     * Create a new IVR menu with the given data.
     *
     * @param  array<string, mixed>  $data  Includes optional prompt_replacements keyed by slot. A UUID selects a recording and null applies the corresponding sound field.
     * @param  list<array<string, mixed>>  $options
     * @param  array<string, array{source_path: string, original_filename: string, mime_type: string}>  $promptUploads
     */
    public function create(array $data, array $options = [], array $promptUploads = []): IvrMenu;

    /**
     * Update an existing IVR menu.
     *
     * @param  array<string, mixed>  $data  Includes optional prompt_replacements keyed by slot. Omitted slots retain their current source.
     * @param  list<array<string, mixed>>|null  $options
     * @param  array<string, array{source_path: string, original_filename: string, mime_type: string}>  $promptUploads
     */
    public function update(IvrMenu $menu, array $data, ?array $options = null, array $promptUploads = [], ?string $optionsRevision = null): IvrMenu;

    /**
     * Delete an IVR menu and its options.
     */
    public function delete(IvrMenu $menu): void;

    /**
     * Get all IVR menus for a given tenant, ordered by name.
     *
     * @return Collection<int, IvrMenu>
     */
    public function getByTenant(int $tenantId): Collection;
}
