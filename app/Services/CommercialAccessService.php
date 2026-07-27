<?php

namespace App\Services;

use App\Models\Account;
use App\Models\User;
use App\Support\CatalogAccess;
use App\Support\PlanFeatureGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CommercialAccessService
{
    public function authorize(
        User $user,
        Model|Account $resource,
        string $permission,
        ?string $module = null,
        bool $catalogRequired = false,
    ): Account {
        $accountId = $resource instanceof Account ? $resource->id : $resource->getAttribute('account_id');
        $account = Account::query()->find($accountId);

        if (! $account || ! $user->belongsToAccount($account->id) || (int) $user->current_account_id !== (int) $account->id) {
            throw new AuthorizationException('This resource does not belong to the active workspace.');
        }

        if (! $user->hasAccountPermission($permission, $account->id)) {
            throw new AuthorizationException('Your workspace role does not allow this action.');
        }

        if ($module && ! (PlanFeatureGate::moduleAccess($account)[$module] ?? false)) {
            throw new AuthorizationException('Upgrade your Shopify plan to use this feature.');
        }

        if ($catalogRequired && ! CatalogAccess::hasSyncedCatalog($account)) {
            throw new ConflictHttpException('Sync the Shopify catalog first.');
        }

        return $account;
    }
}
