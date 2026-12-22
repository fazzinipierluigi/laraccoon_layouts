<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Http\Controllers;

use Fazzinipierluigi\LaraccoonLayouts\Http\Requests\StoreLayoutRequest;
use Fazzinipierluigi\LaraccoonLayouts\Http\Requests\UpdateLayoutRequest;
use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts;
use Fazzinipierluigi\LaraccoonLayouts\Validation\LayoutDataRules;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DatagridLayoutController extends Controller
{
    public function index(Request $request, string $page_key): JsonResponse
    {
        $isV2 = RaccoonLayouts::isV2($request);

        if ($isV2) {
            Validator::make(
                ['page_key' => $page_key],
                ['page_key' => ['regex:' . LayoutDataRules::KEY_REGEX]]
            )->validate();
        }

        $userId = auth()->id();

        $layouts = DatagridLayout::where('page_key', $page_key)
            ->where(function ($q) use ($userId) {
                $q->where('user_id', $userId)
                  ->orWhere('is_public', true);
            })
            ->orderBy('name')
            ->get(['id', 'user_id', 'name', 'layout_data', 'is_public', 'is_default']);

        if (! $isV2) {
            return response()->json($layouts);
        }

        return response()->json([
            'data' => $layouts,
            'meta' => ['can_publish' => RaccoonLayouts::canPublish()],
        ]);
    }

    public function store(StoreLayoutRequest $request): JsonResponse
    {
        $data = $this->layoutAttributes($request, $request->validated());

        if (! empty($data['is_public'])) {
            $this->authorizePublish();
        }

        try {
            $layout = DatagridLayout::create([
                'user_id' => auth()->id(),
                'page_key' => $data['page_key'],
                'name' => $data['name'],
                'layout_data' => $data['layout_data'],
                'is_public' => $data['is_public'] ?? false,
                'is_default' => false,
            ]);
        } catch (QueryException $e) {
            return $this->duplicateName($e);
        }

        return response()->json($layout, 201);
    }

    public function update(UpdateLayoutRequest $request, int $id): JsonResponse
    {
        $layout = $request->layout();

        $data = $this->layoutAttributes($request, $request->validated());

        // Only the switch to public is gated: already public layouts stay manageable by their owner.
        if (! empty($data['is_public']) && ! $layout->is_public) {
            $this->authorizePublish();
        }

        try {
            $layout->update($data);
        } catch (QueryException $e) {
            return $this->duplicateName($e);
        }

        return response()->json($layout);
    }

    public function destroy(int $id): JsonResponse
    {
        $layout = DatagridLayout::where('id', $id)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $layout->delete();

        return response()->json(['message' => 'Deleted']);
    }

    public function setDefault(int $id): JsonResponse
    {
        $layout = DB::transaction(function () use ($id) {
            $owned = DatagridLayout::where('user_id', auth()->id());
            $pageKey = (clone $owned)->where('id', $id)->firstOrFail()->page_key;

            // Locking every row of this user and key serializes concurrent requests.
            $rows = $owned->where('page_key', $pageKey)->orderBy('id')->lockForUpdate()->get();
            $layout = $rows->firstWhere('id', $id) ?? abort(404);

            DatagridLayout::whereIn('id', $rows->where('id', '!=', $id)->modelKeys())
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $layout->update(['is_default' => true]);

            return $layout;
        });

        return response()->json($layout);
    }

    public function copy(Request $request, int $id): JsonResponse
    {
        $layout = DatagridLayout::where('id', $id)
            ->where(function ($q) {
                $q->where('user_id', auth()->id())
                  ->orWhere('is_public', true);
            })
            ->firstOrFail();

        $name = RaccoonLayouts::isV2($request)
            ? DatagridLayout::uniqueName(
                (int) auth()->id(),
                $layout->page_key,
                RaccoonLayouts::messages()['copyPrefix'] . $layout->name
            )
            : 'Copia di ' . $layout->name;

        $create = fn (string $name) => DatagridLayout::create([
            'user_id' => auth()->id(),
            'page_key' => $layout->page_key,
            'name' => $name,
            'layout_data' => $layout->layout_data,
            'is_public' => false,
            'is_default' => false,
        ]);

        try {
            $copy = $create($name);
        } catch (QueryException $e) {
            if (! self::isUniqueViolation($e)) {
                throw $e;
            }

            // Legacy names collide under the optional unique indexes, v2 ones only on a race: one retry with a suffix.
            try {
                $copy = $create(DatagridLayout::uniqueName((int) auth()->id(), $layout->page_key, $name));
            } catch (QueryException $e) {
                return $this->duplicateName($e);
            }
        }

        return response()->json($copy, 201);
    }

    /**
     * The 422 of a name already taken, as the validator would give it; any other database error is rethrown.
     * Needed for legacy requests, which do not validate names, once the optional unique indexes exist.
     */
    private function duplicateName(QueryException $e): JsonResponse
    {
        if (! self::isUniqueViolation($e)) {
            throw $e;
        }

        $message = trans('validation.unique', ['attribute' => 'name']);

        return response()->json(['message' => $message, 'errors' => ['name' => [$message]]], 422);
    }

    private static function isUniqueViolation(QueryException $e): bool
    {
        // Laravel 10+ maps unique violations of every driver to their own exception.
        if (class_exists(UniqueConstraintViolationException::class)) {
            return $e instanceof UniqueConstraintViolationException;
        }

        // Laravel 9: SQLSTATE 23000 covers every integrity constraint, the message tells unique ones apart.
        $state = (string) $e->getCode();

        return $state === '23505'
            || ($state === '23000' && preg_match('/unique|duplicate/i', $e->getMessage()) === 1);
    }

    private function authorizePublish(): void
    {
        abort_unless(RaccoonLayouts::canPublish(), 403);
    }

    /**
     * v2 clients only get the known keys of layout_data stored; legacy ones store it as sent.
     */
    private function layoutAttributes(Request $request, array $data): array
    {
        if (RaccoonLayouts::isV2($request) && isset($data['layout_data'])) {
            // Sanitized from the input: validated() omits keys that have no rule of their own.
            $data['layout_data'] = LayoutDataRules::sanitize($request->input('layout_data'));
        }

        return $data;
    }
}
