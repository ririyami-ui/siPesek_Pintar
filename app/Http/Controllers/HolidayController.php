<?php

namespace App\Http\Controllers;

use App\Models\Holiday;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class HolidayController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        $query = Holiday::query();
        
        if ($user->role === 'teacher') {
            $query->where(function($q) use ($user) {
                // Teachers see their own holidays
                $q->where('user_id', $user->id)
                  // OR holidays created by admins (system-wide)
                  ->orWhereHas('user', function($subQ) {
                      $subQ->whereIn('role', ['admin', 'adminer']);
                  });
            });
        } elseif (!$user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        $holidays = $query->orderBy('date', 'asc')
            ->orderBy('start_date', 'asc')
            ->get();
        return response()->json(['data' => $holidays]);
    }

    public function syncNational(Request $request)
    {
        $year = $request->validate(['year' => 'required|integer|min:2000|max:2100'])['year'];
        $local = Storage::disk('local')->json('data/national_holidays.json') ?? [];
        $items = $local[(string) $year] ?? null;
        $source = 'server_json';

        if (!is_array($items) || count($items) === 0) {
            $response = Http::timeout(15)->get("https://date.nager.at/api/v3/PublicHolidays/{$year}/ID");
            if (!$response->successful() || !is_array($response->json())) {
                return response()->json(['message' => 'Data libur nasional tidak tersedia untuk tahun tersebut.'], 422);
            }
            $items = collect($response->json())->map(fn ($item) => [
                'date' => $item['date'] ?? null,
                'name' => $item['localName'] ?? $item['name'] ?? 'Libur Nasional',
            ])->filter(fn ($item) => $item['date'])->values()->all();
            $source = 'nager_date_api';
        }

        $created = 0;
        foreach ($items as $item) {
            $date = $item['date'] ?? null;
            $title = $item['name'] ?? $item['title'] ?? 'Libur Nasional';
            if (!$date || Holiday::whereDate('date', $date)->where('title', $title)->exists()) continue;
            Holiday::create([
                'user_id' => Auth::id(),
                'title' => $title,
                'date' => $date,
                'start_date' => $date,
                'end_date' => $date,
                'type' => 'national_sync',
                'category' => 'lainnya',
                'is_holiday' => true,
            ]);
            $created++;
        }

        return response()->json(['message' => "{$created} agenda libur nasional {$year} disinkronkan.", 'created' => $created, 'source' => $source]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string',
            'name' => 'nullable|string',
            'date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'type' => 'nullable|string',
            'category' => 'nullable|string',
            'description' => 'nullable|string',
            'is_holiday' => 'boolean',
            'is_emergency' => 'boolean',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
        ]);

        $holiday = Holiday::create([
            'user_id' => Auth::id(),
            ...$validated
        ]);

        return response()->json(['data' => $holiday], 201);
    }

    public function update(Request $request, Holiday $holiday)
    {
        if (!Auth::user()->isAdmin() && $holiday->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'title' => 'sometimes|required|string',
            'name' => 'nullable|string',
            'date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'type' => 'nullable|string',
            'category' => 'nullable|string',
            'description' => 'nullable|string',
            'is_holiday' => 'boolean',
            'is_emergency' => 'boolean',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
        ]);

        $holiday->update($validated);
        return response()->json(['data' => $holiday]);
    }

    public function destroy(Holiday $holiday)
    {
        if (!Auth::user()->isAdmin() && $holiday->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $holiday->delete();
        return response()->json(null, 204);
    }
}
