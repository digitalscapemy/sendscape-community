<?php

namespace App\Http\Controllers;

use App\Models\ContactSegment;
use App\Support\SegmentQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SegmentController extends Controller
{
    public const MAX_PER_ACCOUNT = 50;

    public function index(Request $request): JsonResponse
    {
        $segments = $request->account()->contactSegments()
            ->orderBy('name')
            ->get()
            ->map(fn ($s) => $s->present());

        return response()->json(['data' => $segments]);
    }

    /** Live count for the builder: everyone matching, and the subscribed subset a broadcast would reach. */
    public function count(Request $request): JsonResponse
    {
        $user = $request->account();
        $rules = SegmentQuery::validate($request->input('rules'), $user);

        $matching = SegmentQuery::apply($user->contacts()->getQuery(), $rules);

        return response()->json(['data' => [
            'count' => (clone $matching)->count(),
            'subscribed' => (clone $matching)->whereNull('contacts.unsubscribed_at')->count(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->account();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'rules' => ['required', 'array'],
        ]);
        $rules = SegmentQuery::validate($data['rules'], $user);

        $name = trim($data['name']);
        if ($user->contactSegments()->where('name', $name)->exists()) {
            return response()->json(['message' => 'A segment with this name already exists.'], 422);
        }
        if ($user->contactSegments()->count() >= self::MAX_PER_ACCOUNT) {
            return response()->json(['message' => 'You can have up to '.self::MAX_PER_ACCOUNT.' segments. Delete one to add another.'], 422);
        }

        $segment = $user->contactSegments()->create(['name' => $name, 'rules' => $rules]);

        return response()->json(['data' => $segment->present()], 201);
    }

    public function update(Request $request, ContactSegment $segment): JsonResponse
    {
        $user = $request->account();
        abort_unless($segment->user_id === $user->id, 404);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60'],
            'rules' => ['sometimes', 'required', 'array'],
        ]);

        if (array_key_exists('name', $data)) {
            $name = trim($data['name']);
            $clash = $user->contactSegments()->where('name', $name)->where('id', '!=', $segment->id)->exists();
            if ($clash) {
                return response()->json(['message' => 'A segment with this name already exists.'], 422);
            }
            $segment->name = $name;
        }
        if (array_key_exists('rules', $data)) {
            $segment->rules = SegmentQuery::validate($data['rules'], $user);
        }
        $segment->save();

        return response()->json(['data' => $segment->present()]);
    }

    /** Broadcasts that targeted it keep their row with segment_id nulled (FK) - and then have no audience. */
    public function destroy(Request $request, ContactSegment $segment): JsonResponse
    {
        abort_unless($segment->user_id === $request->account()->id, 404);
        $segment->delete();

        return response()->json(['data' => true]);
    }
}
