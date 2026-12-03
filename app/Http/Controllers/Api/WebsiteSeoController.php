<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\WebsiteAiGenerationException;
use App\Exceptions\WebsiteAiUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Models\WebsitePage;
use App\Services\WebsitePageGenerationService;
use App\Services\WebsiteSeoValidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class WebsiteSeoController extends Controller
{
    public function report(
        Request $request,
        Website $website,
        WebsitePage $page,
        WebsiteSeoValidationService $seo,
    ): JsonResponse {
        Gate::authorize('update', $page);

        $candidate = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:120'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'meta_description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'primary_keyword' => ['sometimes', 'nullable', 'string', 'max:120'],
            'secondary_keywords' => ['sometimes', 'nullable', 'array', 'max:20'],
            'secondary_keywords.*' => ['string', 'max:120'],
            'content' => ['sometimes', 'nullable', 'string', 'max:100000'],
        ]);

        return response()->json([
            'report' => $seo->report($website, $page, $candidate),
        ]);
    }

    public function generate(
        Request $request,
        Website $website,
        WebsitePage $page,
        WebsitePageGenerationService $generation,
        WebsiteSeoValidationService $seo,
    ): JsonResponse {
        Gate::authorize('update', $page);

        $input = $request->validate([
            'brief' => ['required', 'string', 'min:20', 'max:1200'],
            'primary_keyword' => ['required', 'string', 'max:120'],
            'secondary_keywords' => ['sometimes', 'array', 'max:20'],
            'secondary_keywords.*' => ['string', 'max:120'],
        ]);

        try {
            $draft = $generation->generate($website, $page, $input);
        } catch (WebsiteAiUnavailableException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        } catch (WebsiteAiGenerationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        $report = $seo->report(
            $website,
            $page,
            [
                'title' => $draft['page_title'],
                'seo_title' => $draft['seo']['seo_title'],
                'meta_description' => $draft['seo']['meta_description'],
                'primary_keyword' => $draft['seo']['primary_keyword'],
                'secondary_keywords' => $draft['seo']['secondary_keywords'],
                'content' => $draft['content'],
            ],
            $draft['link_suggestions'],
        );

        return response()->json(['draft' => $draft, 'report' => $report]);
    }

    public function generateField(
        Request $request,
        Website $website,
        WebsitePage $page,
        WebsitePageGenerationService $generation,
    ): JsonResponse {
        Gate::authorize('update', $page);

        $input = $request->validate([
            'field' => [
                'required',
                Rule::in([
                    'page_title',
                    'seo_title',
                    'meta_description',
                    'primary_keyword',
                    'secondary_keywords',
                    'section_heading',
                    'section_body',
                    'button_text',
                    'image_alt',
                    'feature_items',
                ]),
            ],
            'current_value' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'content' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'field_context' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $value = $generation->generateField($website, $page, $input);
        } catch (WebsiteAiUnavailableException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        } catch (WebsiteAiGenerationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        return response()->json(['value' => $value]);
    }
}
