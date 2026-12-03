<?php

namespace App\Http\Controllers\Api\SystemOwner;

use App\Http\Controllers\Controller;
use App\Models\FooterTemplate;
use App\Models\HeaderTemplate;
use App\Models\ThemePreset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MasterTemplateController extends Controller
{
    private const TEMPLATE_TYPES = [
        'theme-presets' => [ThemePreset::class, 'themes'],
        'header-templates' => [HeaderTemplate::class, 'templates'],
        'footer-templates' => [FooterTemplate::class, 'templates'],
    ];

    public function index(string $templateType): JsonResponse
    {
        [$modelClass, $collectionKey] = $this->definition($templateType);

        return response()->json([
            $collectionKey => $modelClass::query()
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request, string $templateType): JsonResponse
    {
        [$modelClass] = $this->definition($templateType);
        $attributes = $request->validate($this->rules($templateType));
        $attributes['is_active'] = $attributes['is_active'] ?? true;
        $attributes['is_default'] = false;

        return response()->json([
            'template' => $modelClass::query()->create($attributes),
        ], 201);
    }

    public function update(Request $request, int $id, string $templateType): JsonResponse
    {
        [$modelClass] = $this->definition($templateType);
        $template = $modelClass::query()->findOrFail($id);
        $template->update($request->validate($this->rules($templateType, $id)));

        return response()->json(['template' => $template->refresh()]);
    }

    public function setActivation(Request $request, int $id, string $templateType): JsonResponse
    {
        [$modelClass] = $this->definition($templateType);
        $template = $modelClass::query()->findOrFail($id);
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $template->update(['is_active' => $validated['is_active']]);

        return response()->json(['template' => $template->refresh()]);
    }

    public function destroy(int $id, string $templateType): JsonResponse
    {
        [$modelClass] = $this->definition($templateType);
        $template = $modelClass::query()->findOrFail($id);

        if ($template->is_default) {
            return response()->json([
                'message' => 'The default template cannot be deleted.',
            ], 409);
        }

        $template->delete();

        return response()->json(['message' => 'Template deleted successfully.']);
    }

    /**
     * @return array{class-string<Model>, string}
     */
    private function definition(string $templateType): array
    {
        abort_unless(isset(self::TEMPLATE_TYPES[$templateType]), 404);

        return self::TEMPLATE_TYPES[$templateType];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(string $templateType, ?int $id = null): array
    {
        [$modelClass] = $this->definition($templateType);

        $rules = [
            'name' => [
                $id === null ? 'required' : 'sometimes',
                'string',
                'max:120',
                Rule::unique($modelClass::make()->getTable(), 'name')->ignore($id),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'configuration' => [$id === null ? 'required' : 'sometimes', 'required', 'array'],
            'configuration.*' => ['nullable'],
            'is_active' => ['sometimes', 'boolean'],
        ];

        foreach ([
            'primaryColor',
            'secondaryColor',
            'accentColor',
            'backgroundColor',
            'surfaceColor',
            'textColor',
            'headingColor',
            'linkColor',
            'buttonColor',
            'buttonTextColor',
        ] as $colorKey) {
            $rules["configuration.{$colorKey}"] = [
                'sometimes',
                'nullable',
                'string',
                'regex:/\\A#(?:[0-9a-fA-F]{3}){1,2}\\z/',
            ];
        }

        return $rules;
    }
}
