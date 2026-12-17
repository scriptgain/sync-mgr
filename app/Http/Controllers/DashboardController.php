<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Folder;
use App\Models\SyncEvent;
use App\Support\Bytes;

class DashboardController extends Controller
{
    public function __invoke()
    {
        $user = auth()->user();

        $folders = Folder::visibleTo($user)->count();
        $devices = Device::visibleTo($user)->count();
        $connected = Device::visibleTo($user)->where('status', 'connected')->count();
        $fileCount = (int) Folder::visibleTo($user)->sum('file_count');
        $sizeBytes = (int) Folder::visibleTo($user)->sum('size_bytes');

        $stats = [
            'folders' => $folders,
            'devices' => $devices,
            'connected' => $connected,
            'storage' => Bytes::human($sizeBytes),
        ];

        $events24h = SyncEvent::visibleTo($user)
            ->where(function ($q) {
                $q->where('occurred_at', '>=', now()->subDay())
                    ->orWhere(function ($q2) {
                        $q2->whereNull('occurred_at')->where('created_at', '>=', now()->subDay());
                    });
            })->count();

        $failures = SyncEvent::visibleTo($user)->where('type', 'error')
            ->where(function ($q) {
                $q->where('occurred_at', '>=', now()->subDays(7))
                    ->orWhere(fn ($q2) => $q2->whereNull('occurred_at')->where('created_at', '>=', now()->subDays(7)));
            })->count();

        $attention = Folder::visibleTo($user)->whereIn('status', ['error', 'syncing'])->count();
        $errorFolders = Folder::visibleTo($user)->where('status', 'error')->count();
        $syncingFolders = Folder::visibleTo($user)->where('status', 'syncing')->count();

        $recentFolders = Folder::visibleTo($user)->with('owner:id,name')->latest()->limit(6)->get();
        $recentEvents = SyncEvent::visibleTo($user)->with(['folder:id,name', 'device:id,name'])
            ->latest('occurred_at')->latest('id')->limit(8)->get();

        // 14-day sync activity, bucketed in SQL rather than in PHP. The previous
        // version hydrated every event in the window into Eloquent models and
        // then walked that collection once per day; the same shape in monitor-mgr
        // peaked at 344 MB against a 256 MB pool and 500'd the dashboard once the
        // table grew. COALESCE, DATE() and a conditional SUM are all available on
        // SQLite and MySQL, so the portability the old comment protected holds.
        // app.timezone is UTC and timestamps are stored in it, so DATE() and
        // startOfDay() agree on day boundaries.
        $since = now()->subDays(13)->startOfDay();
        $buckets = SyncEvent::visibleTo($user)
            ->where(function ($q) use ($since) {
                $q->where('occurred_at', '>=', $since)
                    ->orWhere(fn ($q2) => $q2->whereNull('occurred_at')->where('created_at', '>=', $since));
            })
            ->groupBy('day')
            ->selectRaw('DATE(COALESCE(occurred_at, created_at)) as day')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN type = 'completed' THEN 1 ELSE 0 END) as done_total")
            ->selectRaw("SUM(CASE WHEN type IN ('error', 'conflict') THEN 1 ELSE 0 END) as issues_total")
            ->get()
            ->keyBy('day');

        $activity = collect(range(0, 13))->map(function ($i) use ($buckets) {
            $day = now()->subDays(13 - $i)->startOfDay();
            $row = $buckets->get($day->format('Y-m-d'));

            return [
                'label' => $day->format('M j'),
                'total' => (int) ($row->total ?? 0),
                'done' => (int) ($row->done_total ?? 0),
                'issues' => (int) ($row->issues_total ?? 0),
            ];
        })->all();

        $windowTotal = (int) array_sum(array_column($activity, 'total'));

        return view('dashboard', compact(
            'stats', 'events24h', 'attention', 'recentFolders', 'recentEvents',
            'failures', 'fileCount', 'errorFolders', 'syncingFolders',
            'activity', 'windowTotal',
        ));
    }
}
