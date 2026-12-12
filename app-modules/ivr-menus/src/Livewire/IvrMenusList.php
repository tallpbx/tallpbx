<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Livewire;

use App\Support\BaseListComponent;
use App\Support\PanelActor;
use Illuminate\Contracts\View\View;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Services\IvrMenuServiceInterface;
use RuntimeException;

/**
 * Livewire component for listing IVR menus with delete capability.
 * Displays extensions, option counts, and settings for the available menus.
 */
class IvrMenusList extends BaseListComponent
{
    public ?string $pendingDeletionId = null;

    public string $pendingDeletionName = '';

    public ?string $deleteError = null;

    private IvrMenuServiceInterface $ivrMenuService;

    /**
     * Inject the IVR menu service via dependency injection.
     */
    public function boot(IvrMenuServiceInterface $ivrMenuService): void
    {
        $this->ivrMenuService = $ivrMenuService;
    }

    /** Query menu counts on each render so they remain available across Livewire requests. */
    public function render(): View
    {
        $query = $this->isAdminGuard()
            ? IvrMenu::withoutGlobalScope('tenant')
            : IvrMenu::query();

        return parent::render()->with([
            'menus' => $query->withCount('options')->orderBy('name')->get(),
            'canDelete' => PanelActor::can('ivr-menus.delete'),
        ]);
    }

    /**
     * Delete an IVR menu and its associated options.
     */
    public function deleteMenu(string $menuId): void
    {
        $menu = $this->menuForDeletion($menuId);

        try {
            $this->ivrMenuService->delete($menu);
        } catch (RuntimeException $exception) {
            $this->deleteError = $exception->getMessage();

            return;
        }

        $this->cancelMenuDeletion();
        $this->showSuccess(__('admin.ivr_menu_deleted'));
        $this->dispatch('menu-deleted');
    }

    /** Open the shared destructive-action confirmation for one IVR menu. */
    public function confirmMenuDeletion(string $menuId): void
    {
        $menu = $this->menuForDeletion($menuId);
        $this->pendingDeletionId = $menu->id;
        $this->pendingDeletionName = $menu->name;
        $this->deleteError = null;
    }

    /** Close the IVR-menu deletion confirmation without changing the menu. */
    public function cancelMenuDeletion(): void
    {
        $this->pendingDeletionId = null;
        $this->pendingDeletionName = '';
        $this->deleteError = null;
    }

    /** Authorize both the confirmation and the deletion against the selected menu. */
    private function menuForDeletion(string $menuId): IvrMenu
    {
        abort_unless(PanelActor::can('ivr-menus.delete'), 403);

        $menu = IvrMenu::withoutGlobalScope('tenant')->findOrFail($menuId);
        $this->assertCanAccessTenantRecord($menu);

        return $menu;
    }
}
