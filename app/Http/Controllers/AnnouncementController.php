<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\User;
use App\Services\PushNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class AnnouncementController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        $query = Announcement::query();

        if (!$user->isAdmin()) {
            // Siswa dan wali memakai satu akun (role student), sehingga
            // pengumuman ber-audience "parent" juga harus ikut tampil.
            $audiences = ['all', $user->role];
            if ($user->role === 'student') {
                $audiences[] = 'parent';
            }

            $query->whereIn('audience', array_values(array_unique($audiences)));
        }

        if ($request->has('audience')) {
            $query->where('audience', $request->audience);
        }

        $query->orderBy('is_pinned', 'desc')
            ->orderBy('published_at', 'desc')
            ->orderBy('created_at', 'desc');

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'audience' => 'required|in:all,admin,teacher,staff,student,parent',
            'is_pinned' => 'boolean',
            'published_at' => 'nullable|date',
        ]);

        $announcement = Announcement::create([
            ...$validated,
            'created_by' => Auth::id(),
            'is_pinned' => $validated['is_pinned'] ?? false,
            'published_at' => $validated['published_at'] ?? now(),
        ]);

        $this->notifyAudience($announcement);

        return response()->json(['data' => $announcement], 201);
    }

    /**
     * Kirim Web Push ke akun sesuai audience pengumuman.
     * Siswa dan wali memakai satu akun (role student), sehingga audience
     * "parent" juga dikirim ke role student.
     */
    private function notifyAudience(Announcement $announcement): void
    {
        $roles = match ($announcement->audience) {
            'all' => ['admin', 'adminer', 'teacher', 'staff', 'librarian', 'student', 'parent'],
            'parent' => ['parent', 'student'],
            default => [$announcement->audience],
        };

        $users = User::whereIn('role', $roles)
            ->whereNotNull('push_subscription')
            ->get();

        $body = Str::limit(trim(strip_tags($announcement->content)), 120);

        foreach ($users as $user) {
            $url = match ($user->role) {
                'parent' => '/orangtua',
                'student' => '/siswa',
                default => '/pengumuman',
            };

            PushNotificationService::sendToUser(
                $user,
                'Pengumuman Sekolah',
                $announcement->title . ($body !== '' ? ' — ' . $body : ''),
                $url
            );
        }
    }

    public function update(Request $request, Announcement $announcement)
    {
        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'content' => 'sometimes|required|string',
            'audience' => 'sometimes|required|in:all,admin,teacher,staff,student,parent',
            'is_pinned' => 'boolean',
            'published_at' => 'nullable|date',
        ]);

        $announcement->update($validated);
        return response()->json(['data' => $announcement]);
    }

    public function destroy(Announcement $announcement)
    {
        $announcement->delete();
        return response()->json(null, 204);
    }
}