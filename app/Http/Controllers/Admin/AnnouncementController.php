<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Support\ActivityLogger;
use App\Support\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AnnouncementController extends Controller
{
    public function index()
    {
        $announcements = Announcement::query()
            ->latest()
            ->paginate(15);

        return view('admin.announcements.announcements-index', compact('announcements'));
    }

    public function create()
    {
        return view('admin.announcements.announcements-create');
    }

    public function store(Request $request)
    {
        $request->merge(['type' => $request->input('type', 'minimal')]);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:2000'],
            'type' => ['required', Rule::in(['minimal', 'absolute'])],
            'icon' => ['exclude_unless:type,absolute', 'required', Rule::in(Announcement::ICON_KEYS)],
            'start_date' => ['exclude_unless:type,absolute', 'required', 'date_format:Y-m-d'],
            'end_date' => [
                'exclude_unless:type,absolute',
                'required',
                'date_format:Y-m-d',
                'after_or_equal:start_date',
            ],
            'is_active' => ['exclude_unless:type,absolute', 'required', 'boolean'],
        ]);

        [$announcement, $recipientCount] = DB::transaction(function () use ($validated) {
            $announcement = Announcement::create([
                'title' => $validated['title'],
                'body' => $validated['body'],
                'type' => $validated['type'],
                'icon' => $validated['icon'] ?? null,
                'start_date' => $validated['start_date'] ?? null,
                'end_date' => $validated['end_date'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $recipientCount = NotificationService::announceToAll($announcement->title, $announcement->body);

            ActivityLogger::log(
                'announcement.sent',
                auth()->user()->name." sent a {$announcement->type} announcement (\"{$announcement->title}\") to {$recipientCount} user(s).",
                properties: [
                    'title' => $announcement->title,
                    'type' => $announcement->type,
                    'recipient_count' => $recipientCount,
                    'start_date' => $announcement->start_date?->toDateString(),
                    'end_date' => $announcement->end_date?->toDateString(),
                    'is_active' => $announcement->is_active,
                ],
            );

            return [$announcement, $recipientCount];
        });

        $routePrefix = $this->routePrefix();
        $message = "Announcement sent to {$recipientCount} user(s).";
        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'announcement' => $this->serializeAnnouncement($announcement, $routePrefix),
            ]);
        }

        return redirect()
            ->route($routePrefix === 'owner' ? 'owner.announcements' : 'admin.announcements.index')
            ->with('success', $message);
    }

    public function destroy(Announcement $announcement)
    {
        $title = $announcement->title;
        $announcement->delete();

        ActivityLogger::log(
            'announcement.deleted',
            auth()->user()->name." deleted the announcement record \"{$title}\" (the notification already sent to users is unaffected).",
            properties: ['title' => $title],
        );

        $message = 'Announcement deleted.';
        $routePrefix = $this->routePrefix();

        if (request()->wantsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()
            ->route($routePrefix === 'owner' ? 'owner.announcements' : 'admin.announcements.index')
            ->with('success', $message);
    }

    public function setActive(Request $request, Announcement $announcement): JsonResponse
    {
        abort_unless($announcement->type === 'absolute', 404);

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $announcement->update(['is_active' => $validated['is_active']]);

        ActivityLogger::log(
            'announcement.activation_changed',
            auth()->user()->name.' '.($announcement->is_active ? 'activated' : 'deactivated').' the announcement "'.$announcement->title.'".',
            properties: [
                'announcement_id' => $announcement->id,
                'type' => $announcement->type,
                'is_active' => $announcement->is_active,
            ],
        );

        return response()->json([
            'message' => $announcement->is_active ? 'Announcement activated.' : 'Announcement deactivated.',
            'is_active' => $announcement->is_active,
        ]);
    }

    private function routePrefix(): string
    {
        return auth()->user()->role === 'owner' ? 'owner' : 'admin';
    }

    private function serializeAnnouncement(Announcement $announcement, string $routePrefix): array
    {
        return [
            'id' => $announcement->id,
            'title' => $announcement->title,
            'body' => $announcement->body,
            'type' => $announcement->type,
            'icon' => $announcement->icon,
            'start_date' => $announcement->start_date?->format('M d, Y'),
            'end_date' => $announcement->end_date?->format('M d, Y'),
            'is_active' => $announcement->is_active,
            'created_at' => $announcement->created_at->format('M d, Y g:i A'),
            'delete_url' => route($routePrefix.'.announcements.destroy', $announcement),
            'active_url' => route($routePrefix.'.announcements.active', $announcement),
        ];
    }
}
