<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\IntegrationException;
use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Models\WebsiteDomain;
use App\Services\WebsiteDomainsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsiteDomainsController extends Controller
{
    public function __construct(private WebsiteDomainsService $domains) {}

    public function index(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);

        return response()->json($this->domains->information($website));
    }

    public function store(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('update', $website);

        $request->merge(['domain' => $this->normalizeDomain((string) $request->input('domain', ''))]);
        $attributes = $request->validate([
            'domain' => [
                'required',
                'string',
                'max:253',
                'regex:/\A(?=.{1,253}\z)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}\z/',
                Rule::unique('website_domains', 'domain'),
            ],
            'method' => ['sometimes', Rule::in(['A_RECORD', 'NAMESERVER'])],
        ]);
        $this->assertDomainAvailable($attributes['domain'], $website);

        try {
            return response()->json(
                $this->domains->connect($website, $attributes['domain'], $attributes['method'] ?? 'A_RECORD'),
                201,
            );
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    public function verify(Website $website, WebsiteDomain $domain): JsonResponse
    {
        Gate::authorize('update', $website);

        try {
            return response()->json($this->domains->verify($website, $domain));
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    public function makePrimary(Website $website, WebsiteDomain $domain): JsonResponse
    {
        Gate::authorize('update', $website);

        try {
            return response()->json(['domain' => $this->domains->makePrimary($website, $domain)]);
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    public function destroy(Website $website, WebsiteDomain $domain): JsonResponse
    {
        Gate::authorize('update', $website);

        try {
            $this->domains->delete($website, $domain);

            return response()->json(['deleted' => true]);
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    private function assertDomainAvailable(string $domain, Website $website): void
    {
        $aliases = [$domain, 'www.'.$domain];
        $claimedByAnotherWebsite = WebsiteDomain::query()
            ->whereIn('domain', $aliases)
            ->exists()
            || Website::query()
                ->where('id', '<>', $website->id)
                ->where(function ($query) use ($aliases) {
                    $query->whereIn('domain', $aliases)
                        ->orWhereIn('pending_domain', $aliases);
                })
                ->exists();
        $alreadyUsedByWebsite = $website->domains()
            ->whereIn('domain', $aliases)
            ->exists()
            || in_array($domain, [$website->domain, $website->pending_domain], true);

        if ($claimedByAnotherWebsite || $alreadyUsedByWebsite) {
            throw ValidationException::withMessages([
                'domain' => 'This domain or its www alias is already assigned.',
            ]);
        }
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        if (preg_match('/\Ahttps?:\/\//i', $domain) === 1) {
            $domain = (string) parse_url($domain, PHP_URL_HOST);
        }

        $domain = rtrim($domain, '.');
        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }

        if (filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw ValidationException::withMessages([
                'domain' => 'Enter a valid root domain, such as example.com.',
            ]);
        }

        return $domain;
    }
}
