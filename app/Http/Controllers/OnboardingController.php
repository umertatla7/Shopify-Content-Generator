<?php

namespace App\Http\Controllers;

use App\Models\ShopifyStore;
use App\Support\CatalogAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OnboardingController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $account = $request->user()->currentAccount;
        $accountId = $account?->id;

        $primaryStore = $accountId
            ? ShopifyStore::query()
                ->forAccount($accountId)
                ->where('status', 'connected')
                ->withCount(['products', 'collections', 'pages', 'existingBlogs'])
                ->with('latestSyncLog')
                ->latest('id')
                ->first()
            : null;

        $hasSyncedCatalog = CatalogAccess::hasSyncedCatalog($account);

        return Inertia::render('Onboarding/Index', [
            'primaryStore' => $primaryStore,
            'checklist' => [
                'store_connected' => (bool) $primaryStore,
                'catalog_synced' => $hasSyncedCatalog,
            ],
        ]);
    }
}
