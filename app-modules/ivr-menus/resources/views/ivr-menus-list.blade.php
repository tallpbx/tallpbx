<div>
    <x-page-header :title="__('admin.ivr_menus_title')" :tooltip="__('admin.page_info_tooltip')">
        <x-slot:actions>
            <a href="{{ route('panel.ivr-menus.create') }}" wire:navigate class="btn btn-primary btn-sm">
            <x-heroicon-o-plus class="w-4 h-4" />
            {{ __('admin.create_ivr_menu') }}
            </a>
        </x-slot:actions>
    </x-page-header>

    @if ($operationalMessage !== null)
        <x-inline-alert :type="$operationalMessageType" :title="null" class="mb-4">{{ $operationalMessage }}</x-inline-alert>
    @endif

    <div class="card bg-base-100 border border-base-300">
        <div class="overflow-x-auto">
            <table class="table table-zebra text-xs">
                <thead>
                    <tr>
                        <th>{{ __('admin.ivr_menu_name') }}</th>
                        <th>{{ __('admin.ivr_menu_extension') }}</th>
                        <th>{{ __('admin.ivr_menu_options') }}</th>
                        <th>{{ __('admin.ivr_menu_timeout') }}</th>
                        <th>{{ __('admin.ivr_menu_digit_length') }}</th>
                        <th>{{ __('client.status') }}</th>
                        <th>{{ __('client.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($menus as $menu)
                        <tr wire:key="ivr-menu-{{ $menu->id }}"
                            wire:loading.class="opacity-40 pointer-events-none"
                            wire:target="confirmMenuDeletion('{{ $menu->id }}'), deleteMenu('{{ $menu->id }}')">
                            <td class="font-medium">{{ $menu->name }}</td>
                            <td>
                                @if ($menu->extension !== null)
                                    <span class="font-mono">{{ $menu->extension }}</span>
                                @else
                                    <span class="badge badge-warning badge-xs font-mono">{{ __('admin.ivr_menu_extension_pending') }}</span>
                                @endif
                            </td>
                            <td><span class="badge badge-ghost badge-xs font-mono">{{ $menu->options_count }}</span></td>
                            <td>{{ $menu->timeout }}s</td>
                            <td>
                                @if ($menu->digit_length > 0)
                                    {{ $menu->digit_length }} {{ __('admin.ivr_menu_digits') }}
                                @else
                                    <span class="text-base-content/50">{{ __('admin.ivr_menu_variable') }}</span>
                                @endif
                            </td>
                            <td>
                                @if ($menu->enabled)
                                    <span class="badge badge-success badge-xs font-mono">{{ __('admin.enabled') }}</span>
                                @else
                                    <span class="badge badge-neutral badge-xs font-mono opacity-75">{{ __('admin.disabled') }}</span>
                                @endif
                            </td>
                            <td>
                                <div class="flex gap-2">
                                    <x-icon-button icon="heroicon-o-pencil" :label="__('client.edit')" :href="route('panel.ivr-menus.edit', $menu->id)" class="btn-square" />
                                    @if ($canDelete)
                                        <x-icon-button icon="heroicon-o-trash" :label="__('client.delete').' '.$menu->name" wire:click="confirmMenuDeletion('{{ $menu->id }}')" class="btn-square text-error" />
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-8 text-base-content/40">
                                {{ __('admin.no_ivr_menus_found') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($pendingDeletionId !== null)
        <x-confirmation-modal
            :open="true"
            :title="__('admin.modal_delete_ivr_menu_title')"
            :message="__('admin.modal_delete_generic_statement', ['name' => $pendingDeletionName])"
            :confirm-label="__('admin.modal_delete_ivr_menu_confirm')"
            confirm-action="deleteMenu('{{ $pendingDeletionId }}')"
            cancel-action="cancelMenuDeletion"
            :error="$deleteError"
            :error-title="__('admin.modal_delete_ivr_menu_error_title')"
        />
    @endif
</div>
