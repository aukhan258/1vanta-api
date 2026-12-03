<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\IntegrationException;
use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Services\CloudflareDnsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsiteDnsController extends Controller
{
    public function __construct(private CloudflareDnsService $dns) {}

    public function index(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);

        try {
            return response()->json([
                'configured' => filled(config('services.cloudflare.api_token')),
                ...$this->dns->records($website),
            ]);
        } catch (IntegrationException $exception) {
            return response()->json([
                'configured' => filled(config('services.cloudflare.api_token')),
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }
    }

    public function store(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('update', $website);

        $record = $this->validatedRecord($request);

        try {
            return response()->json(['record' => $this->dns->createRecord($website, $record)], 201);
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    public function update(Request $request, Website $website, string $recordId): JsonResponse
    {
        Gate::authorize('update', $website);

        $record = $this->validatedRecord($request);

        try {
            return response()->json(['record' => $this->dns->updateRecord($website, $recordId, $record)]);
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    public function destroy(Website $website, string $recordId): JsonResponse
    {
        Gate::authorize('update', $website);

        try {
            return response()->json($this->dns->deleteRecord($website, $recordId));
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedRecord(Request $request): array
    {
        $record = $request->validate([
            'type' => ['required', Rule::in(['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS'])],
            'name' => ['required', 'string', 'max:253', 'regex:/\A(?:@|[a-zA-Z0-9*._-]+)\z/'],
            'content' => ['required_unless:type,SRV,CAA', 'nullable', 'string', 'max:2048'],
            'ttl' => ['nullable', 'integer', 'in:1,60,120,300,600,900,1800,3600,7200,18000,36000,86400'],
            'proxied' => ['sometimes', 'boolean'],
            'priority' => ['required_if:type,MX', 'nullable', 'integer', 'min:0', 'max:65535'],
            'data' => ['required_if:type,SRV,CAA', 'array:service,proto,name,priority,weight,port,target,flags,tag,value'],
            'data.service' => ['required_if:type,SRV', 'string', 'max:63', 'regex:/\A_[a-zA-Z0-9-]+\z/'],
            'data.proto' => ['required_if:type,SRV', 'string', 'max:63', 'regex:/\A_[a-zA-Z0-9-]+\z/'],
            'data.name' => ['nullable', 'string', 'max:253'],
            'data.priority' => ['required_if:type,SRV', 'integer', 'min:0', 'max:65535'],
            'data.weight' => ['required_if:type,SRV', 'integer', 'min:0', 'max:65535'],
            'data.port' => ['required_if:type,SRV', 'integer', 'min:1', 'max:65535'],
            'data.target' => ['required_if:type,SRV', 'string', 'max:253'],
            'data.flags' => ['required_if:type,CAA', 'integer', 'min:0', 'max:255'],
            'data.tag' => ['required_if:type,CAA', Rule::in(['issue', 'issuewild', 'iodef'])],
            'data.value' => ['required_if:type,CAA', 'string', 'max:2048'],
        ]);

        if ($record['type'] === 'A' && filter_var($record['content'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw ValidationException::withMessages(['content' => 'A records need a valid IPv4 address.']);
        }
        if ($record['type'] === 'AAAA' && filter_var($record['content'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            throw ValidationException::withMessages(['content' => 'AAAA records need a valid IPv6 address.']);
        }

        $targets = match ($record['type']) {
            'CNAME', 'MX', 'NS' => [['content', $record['content']]],
            'SRV' => [['data.target', $record['data']['target']]],
            default => [],
        };
        foreach ($targets as [$field, $target]) {
            if (
                ($record['type'] === 'SRV' && $target === '.')
                || filter_var(rtrim($target, '.'), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            ) {
                continue;
            }

            throw ValidationException::withMessages([
                $field => 'Enter a valid DNS hostname for this record.',
            ]);
        }

        return $record;
    }
}
