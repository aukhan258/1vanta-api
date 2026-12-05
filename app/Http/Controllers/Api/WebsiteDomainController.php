<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\IntegrationException;
use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Models\WebsiteDomain;
use App\Services\WebsiteDomainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsiteDomainController extends Controller
{
    public function __construct(private WebsiteDomainService $domains) {}

    public function show(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);

        return response()->json(['connection' => $this->domains->information($website)]);
    }

    public function validate(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('update', $website);

        $request->merge(['domain' => $this->normalizeDomain((string) $request->input('domain', ''))]);
        $attributes = $request->validate([
            'domain' => [
                'required',
                'string',
                'max:253',
                'regex:/\A(?=.{1,253}\z)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}\z/',
            ],
        ]);
        $this->assertDomainAvailable($attributes['domain'], $website);

        try {
            return response()->json($this->domains->validateDomain($website, $attributes['domain']));
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    public function connect(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('update', $website);

        $request->merge(['domain' => $this->normalizeDomain((string) $request->input('domain', ''))]);
        $attributes = $request->validate([
            'domain' => [
                'required',
                'string',
                'max:253',
                'regex:/\A(?=.{1,253}\z)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}\z/',
                Rule::unique('websites', 'domain')->ignore($website->id),
                Rule::unique('websites', 'pending_domain')->ignore($website->id),
            ],
            'method' => ['required', Rule::in(['A_RECORD', 'NAMESERVER'])],
        ]);
        $this->assertDomainAvailable($attributes['domain'], $website);

        try {
            return response()->json(
                $this->domains->connect($website, $attributes['domain'], $attributes['method']),
                201,
            );
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    private function assertDomainAvailable(string $domain, Website $website): void
    {
        $aliases = [$domain, 'www.'.$domain];
        $claimedByAnotherWebsite = Website::query()
            ->where('id', '<>', $website->id)
            ->where(function ($query) use ($aliases) {
                $query->whereIn('domain', $aliases)
                    ->orWhereIn('pending_domain', $aliases);
            })
            ->exists()
            || WebsiteDomain::query()
                ->whereIn('domain', $aliases)
                ->where('website_id', '<>', $website->id)
                ->exists();
        $alreadyAssignedToWebsite = $website->domains()
            ->whereIn('domain', $aliases)
            ->exists();

        if ($claimedByAnotherWebsite || $alreadyAssignedToWebsite) {
            throw ValidationException::withMessages([
                'domain' => 'This domain or its www alias is already assigned to another website.',
            ]);
        }
    }

    public function verify(Website $website): JsonResponse
    {
        Gate::authorize('update', $website);

        try {
            return response()->json($this->domains->verify($website));
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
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
