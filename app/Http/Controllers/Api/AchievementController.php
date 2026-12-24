<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Achievement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Rap2hpoutre\FastExcel\FastExcel;

class AchievementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request, true);
        $query = $this->applyFilters(Achievement::query()->where('user_id', auth()->id()), $filters);

        return $this->successResponse($query->orderByDesc('achieved_on')->orderByDesc('id')->paginate($filters['per_page'] ?? 10)->withQueryString());
    }

    public function stats(Request $request): JsonResponse
    {
        $counts = $this->applyFilters(Achievement::query()->where('user_id', auth()->id()), $this->filters($request))
            ->selectRaw('type, count(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $workplace = (int) ($counts['workplace'] ?? 0);
        $personal = (int) ($counts['personal'] ?? 0);
        $other = (int) ($counts['other'] ?? 0);

        return $this->successResponse([
            'workplace' => $workplace,
            'personal' => $personal,
            'other' => $other,
            'total' => $workplace + $personal + $other,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $image = $data['image'] ?? null;
        unset($data['image']);
        if ($image) {
            $data['image_url'] = $image->store('achievements/images', 'public');
            if ($data['image_url'] === false) throw new \RuntimeException('Unable to store achievement image.');
        }
        try {
            $achievement = Achievement::create([...$data, 'user_id' => auth()->id()]);
        } catch (\Throwable $exception) {
            if (! empty($data['image_url'])) Storage::disk('public')->delete($data['image_url']);
            throw $exception;
        }

        return $this->successResponse($achievement, 'Achievement added successfully.', 201);
    }

    public function storeBulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'achievements' => ['required', 'array', 'min:1', 'max:100'],
            'achievements.*.type' => ['required', 'in:workplace,personal,other'],
            'achievements.*.title' => ['required', 'string', 'max:160'],
            'achievements.*.description' => ['nullable', 'string', 'max:4000'],
            'achievements.*.achieved_on' => ['required', 'date'],
            'achievements.*.organization' => ['nullable', 'string', 'max:160'],
            'achievements.*.reference_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $achievements = DB::transaction(fn () => collect($data['achievements'])
            ->map(fn (array $achievement) => Achievement::create([...$achievement, 'user_id' => auth()->id()]))
            ->values());

        return $this->successResponse($achievements, $achievements->count().' achievements added successfully.', 201);
    }

    public function export(Request $request)
    {
        $achievements = $this->applyFilters(Achievement::query()->where('user_id', auth()->id()), $this->filters($request))
            ->orderByDesc('achieved_on')
            ->orderByDesc('id')
            ->cursor();

        return (new FastExcel($achievements))->download(
            'achievements-'.now()->format('Y-m-d').'.csv',
            fn (Achievement $achievement) => [
                'Type' => ucfirst($achievement->type),
                'Title' => $achievement->title,
                'Date achieved' => $achievement->achieved_on?->format('Y-m-d'),
                'Organisation or place' => $achievement->organization,
                'Description' => $achievement->description,
                'Reference' => $achievement->reference_url,
            ]
        );
    }

    public function update(Request $request, int $achievementId): JsonResponse
    {
        $achievement = Achievement::query()->where('user_id', auth()->id())->findOrFail($achievementId);
        $data = $this->validated($request, false);
        $image = $data['image'] ?? null;
        unset($data['image']);
        $previousImage = $achievement->image_url;
        if ($image) {
            $data['image_url'] = $image->store('achievements/images', 'public');
            if ($data['image_url'] === false) throw new \RuntimeException('Unable to store achievement image.');
        }
        try {
            $achievement->update($data);
        } catch (\Throwable $exception) {
            if (! empty($data['image_url'])) Storage::disk('public')->delete($data['image_url']);
            throw $exception;
        }
        if ($image) $this->deleteImage($previousImage);

        return $this->successResponse($achievement, 'Achievement updated successfully.');
    }

    public function destroy(int $achievementId): JsonResponse
    {
        $achievement = Achievement::query()->where('user_id', auth()->id())->findOrFail($achievementId);
        $achievement->delete();
        $this->deleteImage($achievement->image_url);

        return $this->successResponse([], 'Achievement deleted successfully.');
    }

    private function validated(Request $request, bool $creating = true): array
    {
        return $request->validate([
            'type' => [$creating ? 'required' : 'sometimes', 'in:workplace,personal,other'],
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:4000'],
            'achieved_on' => [$creating ? 'required' : 'sometimes', 'date'],
            'organization' => ['nullable', 'string', 'max:160'],
            'reference_url' => ['nullable', 'string', 'max:2048'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,gif,webp,bmp,avif,heic,heif', 'max:5120'],
        ]);
    }

    private function deleteImage(?string $path): void
    {
        if ($path && str_starts_with($path, 'achievements/images/')) {
            Storage::disk('public')->delete($path);
        }
    }

    private function filters(Request $request, bool $includePerPage = false): array
    {
        return $request->validate([
            'type' => ['nullable', 'in:workplace,personal,other'],
            'year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'per_page' => $includePerPage ? ['nullable', 'integer', 'min:1', 'max:50'] : ['nullable'],
        ]);
    }

    private function applyFilters(Builder $query, array $filters): Builder
    {
        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (! empty($filters['year'])) {
            $query->whereYear('achieved_on', $filters['year']);
        }
        if (! empty($filters['start_date'])) {
            $query->whereDate('achieved_on', '>=', $filters['start_date']);
        }
        if (! empty($filters['end_date'])) {
            $query->whereDate('achieved_on', '<=', $filters['end_date']);
        }

        return $query;
    }
}
