<?php

namespace App\Http\Controllers\Teacher;

use App\Exceptions\GeminiException;
use App\Http\Controllers\Controller;
use App\Models\Portfolio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PortfolioController extends Controller
{
    protected $geminiService;

    public function __construct(\App\Services\GeminiService $geminiService)
    {
        $this->geminiService = $geminiService;
    }

    public function index(Request $request)
    {
        $query = Portfolio::where('user_id', Auth::id());

        if ($request->filled('academic_year')) {
            $query->where('academic_year', $request->academic_year);
        }

        if ($request->filled('semester')) {
            $query->where('semester', $request->semester);
        }

        if ($request->filled('subject')) {
            $query->where('subject', $request->subject);
        }

        $portfolio = $query->orderBy('created_at', 'desc')->first();

        return response()->json(['data' => $portfolio]);
    }

    public function generate(Request $request)
    {
        $request->validate([
            'academic_year' => 'required|string',
            'semester' => 'required|string',
            'subject' => 'nullable|string',
        ]);

        // Cari atau buat baru berdasarkan tahun/semester/mapel/user
        $portfolio = Portfolio::updateOrCreate(
            [
                'user_id' => Auth::id(),
                'academic_year' => $request->academic_year,
                'semester' => $request->semester,
                'subject' => $request->subject,
            ],
            [
                'content' => $request->existing_chapters ?? [],
                'status' => 'draft'
            ]
        );

        // PANGGIL AI UNTUK GENERATE KONTEN
        if ($request->has('chapter_id')) {
            $currentContent = $portfolio->content ?? [];
            if (isset($currentContent['chapters'])) {
                $currentContent = $currentContent['chapters'];
            }

            try {
                $aiContent = $this->geminiService->generatePortfolioChapter([
                    'chapter_id' => $request->chapter_id,
                    'context' => $request->context ?? [],
                    'user' => Auth::user(),
                    'subject' => $request->subject
                ]);

                $currentContent[$request->chapter_id] = [
                    'content' => $aiContent,
                    'status' => 'done',
                    'updatedAt' => now()
                ];
                $portfolio->content = $currentContent;
                $portfolio->save();
            } catch (GeminiException $e) {
                return response()->json([
                    'message' => 'AI (Gemini) gagal merespon: ' . $e->getMessage() . '. Mohon periksa API Key Anda di menu Profil atau coba ganti model ke "Gemini 1.5 Flash".'
                ], 422);
            }
        }

        return response()->json($portfolio);
    }

    public function show($id)
    {
        $portfolio = Portfolio::where('user_id', Auth::id())->findOrFail($id);
        return response()->json($portfolio);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'content' => 'required|array',
        ]);

        $portfolio = Portfolio::where('user_id', Auth::id())->findOrFail($id);
        $portfolio->update([
            'content' => $request->content,
            'status' => 'completed'
        ]);

        return response()->json($portfolio);
    }
}
