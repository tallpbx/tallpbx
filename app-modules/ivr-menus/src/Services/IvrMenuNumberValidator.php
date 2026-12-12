<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Services;

use App\Contracts\DialplanGuardXmlContributor;
use App\Services\DialplanContext;
use App\Services\ModuleState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\CallFlows\Models\CallFlow;
use Modules\Extensions\Models\Extension;
use Modules\FeatureCodes\Models\FeatureCode;
use Modules\IvrMenus\Models\IvrMenu;
use SimpleXMLElement;

/** Reserves menu aliases and dialable extensions within their owning tenant. */
class IvrMenuNumberValidator
{
    /** Resolve tenant contexts and enabled dialplan contributors. */
    public function __construct(private readonly DialplanContext $contexts, private readonly ModuleState $modules) {}

    /** Reject names or extensions already reserved in the owning tenant. */
    public function validate(IvrMenu $menu): void
    {
        $peers = IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)
            ->when($menu->exists, fn (Builder $query) => $query->whereKeyNot($menu->id));

        if (! $menu->exists || $menu->isDirty(['name', 'tenant_id'])) {
            $this->validateName($menu->name, $peers);
        }

        $number = $menu->extension;
        if ($number === null) {
            return;
        }

        if (! preg_match('/\A[0-9]{1,20}\z/', $number)) {
            throw ValidationException::withMessages(['extension' => 'Enter an extension with 1 to 20 digits.']);
        }

        if ((clone $peers)->where('legacy_name', $number)->exists()) {
            $this->reserved('legacy IVR alias');
        }

        if ($peers->where(fn (Builder $query) => $query->where('extension', $number)->orWhere('name', $number))->exists()) {
            $this->reserved('IVR menu');
        }

        if (Extension::withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)
            ->where(fn (Builder $query) => $query->where('extension_number', $number)->orWhere('number_alias', $number))->exists()) {
            $this->reserved('extension');
        }

        foreach ([[FeatureCode::class, 'code', 'feature code'], [CallFlow::class, 'extension', 'call flow']] as [$model, $column, $type]) {
            if (class_exists($model) && Schema::hasTable((new $model)->getTable())
                && $model::withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)->where($column, $number)->exists()) {
                $this->reserved($type);
            }
        }

        $this->validateContributorDestinations($menu->tenant_id, $number);
    }

    /** @param Builder<IvrMenu> $peers */
    private function validateName(string $name, Builder $peers): void
    {
        if ((clone $peers)->where('legacy_name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'This name is reserved by a legacy IVR alias.']);
        }

        if ((clone $peers)->where(fn (Builder $query) => $query->where('name', $name)->orWhere('extension', $name))->exists()) {
            throw ValidationException::withMessages(['name' => 'An IVR menu with this name already exists in this tenant.']);
        }
    }

    /** Check exact dialplan routes that would match before the IVR. */
    private function validateContributorDestinations(int $tenantId, string $number): void
    {
        $context = $this->contexts->internal((string) $tenantId);

        foreach (app()->tagged('dialplan.xml') as $contributor) {
            if ($contributor instanceof IvrMenuService || $contributor instanceof DialplanGuardXmlContributor
                || $contributor->getDialplanPriority() > IvrMenuService::DialplanPriority
                || ! $this->modules->isEnabledForClass($contributor)) {
                continue;
            }

            $fragment = $contributor->generateDialplanXml($tenantId, $context, $number);
            if ($fragment === null || $fragment === '') {
                continue;
            }

            $xml = simplexml_load_string('<context>'.$fragment.'</context>', SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            if ($xml === false) {
                continue;
            }

            foreach ($xml->xpath('./extension[not(@continue="true")]/condition[@field="destination_number"][action]') ?: [] as $condition) {
                $expression = (string) $condition['expression'];
                // Match literal numbers and anchored lists such as ^(911|112)$.
                if ($expression === '^'.$number.'$'
                    || (preg_match('/\A\^\(([0-9]+(?:\|[0-9]+)*)\)\$\z/', $expression, $match) && in_array($number, explode('|', $match[1]), true))) {
                    $type = Str::lower(Str::headline(Str::beforeLast(class_basename($contributor), 'Service')));
                    $this->reserved($type);
                }
            }
        }
    }

    /** Report the type of dialplan destination that already uses the number. */
    private function reserved(string $type): never
    {
        throw ValidationException::withMessages(['extension' => "This extension is reserved by this destination type: {$type}."]);
    }
}
