<?php

namespace App\Http\Controllers;

use App\Models\ContactGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContactGroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $groups = $request->account()->contactGroups()
            ->withCount('contacts')
            ->orderBy('name')
            ->get()
            ->map(fn ($g) => $g->present());

        return response()->json(['data' => $groups]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
        ]);

        $name = trim($data['name']);
        if ($request->account()->contactGroups()->where('name', $name)->exists()) {
            return response()->json(['message' => 'A group with this name already exists.'], 422);
        }

        $group = $request->account()->contactGroups()->create(['name' => $name]);

        return response()->json(['data' => $group->present()], 201);
    }

    public function update(Request $request, ContactGroup $contactGroup): JsonResponse
    {
        abort_unless($contactGroup->user_id === $request->account()->id, 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
        ]);

        $name = trim($data['name']);
        $clash = $request->account()->contactGroups()
            ->where('name', $name)->where('id', '!=', $contactGroup->id)->exists();
        if ($clash) {
            return response()->json(['message' => 'A group with this name already exists.'], 422);
        }

        $contactGroup->update(['name' => $name]);

        return response()->json(['data' => $contactGroup->present()]);
    }

    /**
     * Deleting a group detaches members (pivot cascade); the contacts
     * themselves are untouched.
     */
    public function destroy(Request $request, ContactGroup $contactGroup): JsonResponse
    {
        abort_unless($contactGroup->user_id === $request->account()->id, 404);
        $contactGroup->delete();

        return response()->json(['data' => true]);
    }
}
