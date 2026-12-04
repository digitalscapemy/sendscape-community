<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Jobs\PrepareAnnouncement;
use App\Mail\Announcement as AnnouncementMail;
use App\Models\Announcement;
use App\Services\PlatformMailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Product announcements from Sendscape to its own opted-in users.
 *
 * Operator-only. Sends fan out through PrepareAnnouncement /
 * SendAnnouncementChunk on the queue, and every individual send still passes
 * through PlatformMailer - so the opt-in check, the purged-tombstone guard
 * and the once-per-announcement claim all still apply, and an operator cannot
 * accidentally mail someone who unsubscribed an hour ago.
 */
class AnnouncementController extends Controller
{
    use PerPage;

    public function index(Request $request): JsonResponse
    {
        $announcements = Announcement::with('author:id,name')->latest()->paginate($this->perPage($request, 25));

        return response()->json(
            $announcements->through(fn (Announcement $a) => $a->present())
        );
    }

    public function show(Announcement $announcement): JsonResponse
    {
        return response()->json(['data' => $announcement->load('author:id,name')->present()]);
    }

    /** How many people a send would reach right now. */
    public function audience(): JsonResponse
    {
        return response()->json(['data' => ['count' => Announcement::audienceQuery()->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $announcement = new Announcement($data);
        $announcement->forceFill(['created_by' => $request->user()->id])->save();

        return response()->json(['data' => $announcement->present()], 201);
    }

    public function update(Request $request, Announcement $announcement): JsonResponse
    {
        // Once it has left the building the content is history, not a draft.
        abort_unless($announcement->status === 'draft', 422, 'Only a draft can be edited.');

        $announcement->update($this->validated($request));

        return response()->json(['data' => $announcement->fresh()->present()]);
    }

    public function destroy(Announcement $announcement): JsonResponse
    {
        abort_unless($announcement->status === 'draft', 422, 'Only a draft can be deleted.');

        $announcement->delete();

        return response()->json(['data' => true]);
    }

    /**
     * Send a copy to the operator alone, to check how it renders.
     *
     * Uses its own catalogue key rather than news.announcement: that one is
     * opt-in and deduped per announcement, so a test would both be silently
     * dropped for an operator who has product news off, AND burn the claim
     * their real copy needs.
     */
    public function testSend(Request $request, Announcement $announcement, PlatformMailer $mailer): JsonResponse
    {
        $operator = $request->user();

        $mailer->send(
            $operator,
            'news.announcement_test',
            new AnnouncementMail($announcement, $operator),
        );

        return response()->json(['data' => true]);
    }

    public function send(Announcement $announcement): JsonResponse
    {
        abort_unless($announcement->status === 'draft', 422, 'This announcement has already been sent.');

        $announcement->forceFill(['status' => 'sending', 'error' => null])->save();

        PrepareAnnouncement::dispatch($announcement->id);

        return response()->json(['data' => $announcement->fresh()->present()]);
    }

    /** @return array<string, string> */
    protected function validated(Request $request): array
    {
        return $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'html' => ['required', 'string', 'max:200000'],
        ]);
    }
}
