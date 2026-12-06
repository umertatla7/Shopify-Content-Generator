<?php

namespace App\Http\Controllers;

use App\Models\Competitor;
use App\Models\ShopifyStore;
use App\Services\CompetitorAnalysisService;
use App\Support\PlanFeatureGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class CompetitorController extends Controller
{
    public function index(Request $request, CompetitorAnalysisService $service): Response
    {
        $account = $request->user()->currentAccount;
        abort_unless($account && PlanFeatureGate::moduleAccess($account)['competitors'], 403);

        return Inertia::render('Competitors/Index', [
            'stores' => ShopifyStore::forAccount($account)->orderBy('name')->get(['id', 'name', 'shop_domain', 'shop_url']),
            'competitors' => Competitor::forAccount($account)->with('store:id,name')->latest()->get(),
            'searchConfigured' => $service->configured(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $account = $request->user()->currentAccount;
        abort_unless($account && PlanFeatureGate::moduleAccess($account)['competitors'], 403);
        $validated = $request->validate(['shopify_store_id' => ['required', 'integer'], 'url' => ['required', 'url:http,https', 'max:2048'], 'name' => ['nullable', 'string', 'max:255']]);
        $store = ShopifyStore::forAccount($account)->findOrFail($validated['shopify_store_id']);
        $domain = preg_replace('/^www\./', '', strtolower((string) parse_url($validated['url'], PHP_URL_HOST)));
        if (blank($domain) || $domain === 'localhost' || str_ends_with($domain, '.local')) throw ValidationException::withMessages(['url' => 'Enter a public competitor website.']);

        Competitor::query()->updateOrCreate(
            ['shopify_store_id' => $store->id, 'domain' => $domain],
            ['account_id' => $account->id, 'created_by' => $request->user()->id, 'name' => $validated['name'] ?: $domain, 'url' => $validated['url'], 'source' => 'manual', 'status' => 'active', 'confidence' => 100, 'reason' => 'Added by the merchant.']
        );
        return back()->with('status', 'Competitor added.');
    }

    public function discover(Request $request, CompetitorAnalysisService $service): RedirectResponse
    {
        $account = $request->user()->currentAccount;
        abort_unless($account && PlanFeatureGate::moduleAccess($account)['competitors'], 403);
        $validated = $request->validate(['shopify_store_id' => ['required', 'integer']]);
        $store = ShopifyStore::forAccount($account)->findOrFail($validated['shopify_store_id']);
        try { $service->discover($store, $request->user()->id); } catch (Throwable $e) { return back()->withErrors(['discovery' => $e->getMessage()]); }
        return back()->with('status', 'Competitor candidates found.');
    }

    public function analyze(Request $request, Competitor $competitor, CompetitorAnalysisService $service): RedirectResponse
    {
        abort_unless($competitor->account_id === $request->user()->current_account_id, 404);
        try { $service->analyze($competitor); } catch (Throwable $e) { return back()->withErrors(['analysis' => $e->getMessage()]); }
        return back()->with('status', 'Competitor analysis updated.');
    }

    public function destroy(Request $request, Competitor $competitor): RedirectResponse
    {
        abort_unless($competitor->account_id === $request->user()->current_account_id, 404);
        $competitor->delete();
        return back()->with('status', 'Competitor removed.');
    }
}
