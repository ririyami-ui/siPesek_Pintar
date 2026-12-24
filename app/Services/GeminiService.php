<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class GeminiService
{
    protected string $apiKey;
    protected string $baseUrl = 'https://generativelanguage.googleapis.com/v1beta';
    protected string $model = 'gemini-4-hydrogen';

    public function __construct()
    {
        // Settings will be resolved lazily in callGeminiApi
    }

    /**
     * Centralized logic to resolve API Key and Model from Profile or Config
     */
    protected function resolveSettings(): void
    {
        // 1. Start with config defaults
        $this->apiKey = (string) config('services.gemini.api_key', '');
        if ($this->apiKey === 'your_gemini_api_key_here') $this->apiKey = '';
        
        // No hardcoded default model anymore
        $this->model = ''; 

        // 2. Load Master Admin (School Owner) profile for fallback
        $primaryAdminId = \App\Models\User::whereIn('role', ['admin', 'adminer'])
            ->orderBy('id', 'asc')
            ->value('id');
        
        $adminProfile = $primaryAdminId ? \App\Models\UserProfile::where('user_id', $primaryAdminId)->first() : null;

        // 3. Resolve for current logged in user
        if (auth()->check()) {
            $currentUser = auth()->user();
            $userProfile = \App\Models\UserProfile::where('user_id', $currentUser->id)->first();
            
            // IF STUDENT: Always use Admin's Key (Students don't have their own keys)
            if ($currentUser->role === 'student') {
                $this->apiKey = $adminProfile->google_ai_api_key ?? $this->apiKey;
                $this->model = $adminProfile->gemini_model ?? $this->model;
            } 
            // IF TEACHER/ADMIN: Use their own key if available, else fallback to master admin
    else if ($userProfile) {
        $this->apiKey = $userProfile->google_ai_api_key ?: ($adminProfile?->google_ai_api_key ?? $this->apiKey);
        $this->model = $userProfile->gemini_model ?: ($adminProfile?->gemini_model ?? '');
            }
        }

        // Jika masih kosong, ambil dari admin manapun yang punya setting
        if (empty($this->model) && $adminProfile) {
            $this->model = $adminProfile->gemini_model;
        }

        // Jika masih kosong, gunakan default dari config (jangan pernah kosong,
        // karena URL model kosong akan menghasilkan request 404 dari API Gemini).
        if (empty($this->model)) {
            $this->model = (string) config('services.gemini.model', 'gemini-4-hydrogen');
        }

        // Model lama yang sudah di-shutdown/deprecated dipetakan ke pengganti aktif.
        $this->model = $this->normalizeModel($this->model);

        // Clean values
        if ($this->apiKey === 'your_gemini_api_key_here') $this->apiKey = '';
    }

    /**
     * Petakan model lama ke pengganti yang masih aktif.
     */
    protected function normalizeModel(?string $model): string
    {
        $model = trim((string) $model);
        $prefix = str_starts_with($model, 'models/') ? 'models/' : '';
        $name = $prefix !== '' ? substr($model, 7) : $model;

        $aliases = [
            'gemini-1.5-flash' => 'gemini-3.5-flash-lite',
            'gemini-3-pro-preview' => 'gemini-4-hydrogen',
            'gemini-3.1-flash-lite-preview' => 'gemini-3.5-flash-lite',
            'gemini-3.5-flash' => 'gemini-3.6-flash',
            'gemini-3.7-flash' => 'gemini-3.8-flash',
            'gemini-3-flash-preview' => 'gemini-3.6-flash',
        ];

        return $prefix . ($aliases[$name] ?? $name);
    }

    /**
     * Cek apakah Gemini sudah terkonfigurasi (API key tersedia).
     * Tanpa HTTP call — murah untuk gate eksekusi AI.
     */
    public function isConfigured(): bool
    {
        $this->resolveSettings();
        return !empty($this->apiKey);
    }

    /**
     * Unified core method to call Gemini API with robust retry logic
     * Supports both simple strings and structured content (history/parts)
     */
    public function callGeminiApi($promptOrContents, string $modelOverride = null, int $maxTokens = 4096, float $temperature = 0.7, ?string $systemInstruction = null, bool $isJson = false, string $apiKeyOverride = '', ?string &$finishReason = null): ?string
    {
        // Resolve settings here instead of constructor to ensure auth() is ready
        $this->resolveSettings();

        // Override API key when testing a key that is not yet saved
        if ($apiKeyOverride !== '') {
            $this->apiKey = $apiKeyOverride;
        }

        $retries = 3;
        $delay = 1000; // 1 second initial delay
        $lastError = null;
        $finalModel = $this->normalizeModel($modelOverride ?: $this->model);

        for ($i = 0; $i < $retries; $i++) {
            try {
                if (!$this->apiKey) {
                    throw new \Exception('Gemini API Key is not configured.');
                }

                // Handle both string prompt and structured contents array
                $contents = is_string($promptOrContents) 
                    ? [['role' => 'user', 'parts' => [['text' => $promptOrContents]]]]
                    : $promptOrContents;

                // Pastikan format model benar (models/nama-model)
                $modelPath = str_starts_with($finalModel, 'models/') ? $finalModel : "models/{$finalModel}";

                // Gemini 3.8 Flash dan Gemini 4 tidak menerima temperature/top_p/top_k
                // (deprecated sampling params) dan memakai thinkingConfig (thinkingLevel).
                $usesThinkingConfig = str_starts_with($finalModel, 'gemini-3.8-flash')
                    || str_starts_with($finalModel, 'gemini-4-');

                $genConfig = [
                    'maxOutputTokens' => $maxTokens,
                ];

                if ($usesThinkingConfig) {
                    $genConfig['thinkingConfig'] = ['thinkingLevel' => 'MEDIUM'];
                } else {
                    $genConfig['temperature'] = $temperature;
                }

                if ($isJson) {
                    $genConfig['responseMimeType'] = 'application/json';
                }

                $payload = [
                    'contents' => $contents,
                    'generationConfig' => $genConfig,
                ];

                if ($systemInstruction) {
                    $payload['systemInstruction'] = [
                        'role' => 'system',
                        'parts' => [['text' => $systemInstruction]]
                    ];
                }

                $response = Http::timeout(120)->post(
                    "{$this->baseUrl}/{$modelPath}:generateContent?key={$this->apiKey}",
                    $payload
                );

                if ($response->successful()) {
                    $data = $response->json();
                    $finishReason = $data['candidates'][0]['finishReason'] ?? null;
                    // Model thinking dapat mengembalikan part thought sebelum jawaban.
                    // Ambil text terakhir yang bukan thought agar tidak membaca summary/signatura.
                    $parts = $data['candidates'][0]['content']['parts'] ?? [];
                    if (!is_array($parts)) {
                        $parts = [];
                    }
                    $text = null;
                    foreach (array_reverse($parts) as $part) {
                        if (!empty($part['thought'])) {
                            continue;
                        }
                        if (isset($part['text']) && $part['text'] !== '') {
                            $text = $part['text'];
                            break;
                        }
                    }
                    if ($text === null) {
                        throw new \App\Exceptions\GeminiException('Gemini response empty (possibly blocked)');
                    }
                    return $text;
                }

                $status = $response->status();
                $errorBody = $response->json();
                $errorMessage = $errorBody['error']['message'] ?? 'Unknown Error';
                $lastError = "$status: $errorMessage";

                Log::warning("Gemini API Attempt " . ($i + 1) . " failed ($status): $errorMessage");

                // Retry on transient errors
                if ($status === 503 || $status === 429 || $status === 504) {
                    if ($i < $retries - 1) {
                        usleep($delay * 1000);
                        $delay *= 2;
                        continue;
                    }
                }

                throw new \Exception("Gemini API Error ($status): $errorMessage");

            } catch (\Exception $e) {
                $lastError = $e->getMessage();
                if ($i < $retries - 1 && (str_contains($lastError, 'timed out') || str_contains($lastError, '503') || str_contains($lastError, '429'))) {
                    Log::warning("Retrying Gemini API after exception: $lastError");
                    usleep($delay * 1000);
                    $delay *= 2;
                    continue;
                }
                Log::error('Gemini API Fatal Error', ['error' => $lastError]);
                throw new \App\Exceptions\GeminiException($lastError);
            }
        }

        throw new \App\Exceptions\GeminiException($lastError ?? 'Gemini API failed after all retries');
    }


    /**
     * Backward compatibility / Shorthand for text generation
     */
    public function generateText(string $prompt, array $options = []): ?string
    {
        return $this->callGeminiApi(
            $prompt, 
            $options['model'] ?? null, 
            $options['maxTokens'] ?? 2048, 
            $options['temperature'] ?? 0.7
        );
    }


    /**
     * Analyze teaching journal
     */
    public function analyzeJournal(array $journalData): ?array
    {
        $cacheKey = 'journal_analysis_' . md5(json_encode($journalData));
        
        return Cache::remember($cacheKey, 3600, function () use ($journalData) {
            $prompt = $this->buildJournalAnalysisPrompt($journalData);
            $response = $this->generateText($prompt);

            if (!$response) {
                return null;
            }

            return [
                'analysis' => $response,
                'cached' => false,
            ];
        });
    }

    /**
     * Generate Lesson Plan (RPP)
     */
    public function generateLessonPlan(array $data)
    {
        $prompt = $this->buildLessonPlanPrompt($data);
        return $this->generateText($prompt, ['maxTokens' => 4096]);
    }

    /**
     * Generate Quiz
     */
    public function generateQuiz(array $data)
    {
        $prompt = $this->buildQuizPrompt($data);
        return $this->generateText($prompt, ['maxTokens' => 3072]);
    }

    /**
     * Generate Handout
     */
    public function generateHandout(array $data)
    {
        $prompt = $this->buildHandoutPrompt($data);
        return $this->generateText($prompt, ['maxTokens' => 4096]);
    }

    /**
     * Generate Worksheet (LKPD)
     */
    public function generateWorksheet(array $data)
    {
        $prompt = $this->buildWorksheetPrompt($data);
        return $this->generateText($prompt, ['maxTokens' => 3072]);
    }

    /**
     * Generate Portfolio Chapter
     */
    public function generatePortfolioChapter(array $data)
    {
        $prompt = $this->buildPortfolioPrompt($data);
        $systemInstruction = "Anda adalah Smartty, asisten AI profesional buatan Bapak Ririyami, S.Kom. Gunakan gaya bahasa santai tapi profesional (Deep Learning BSKAP 2025). JANGAN gunakan sapaan pembuka/penutup, langsung berikan konten Markdown formal untuk isi bab portofolio.";
        $finishReason = null;
        $content = $this->callGeminiApi($prompt, null, 8192, 0.8, $systemInstruction, false, '', $finishReason);
        if ($finishReason === 'MAX_TOKENS') {
            throw new GeminiException('Bab ini terpotong karena batas panjang respons AI. Silakan susun ulang; sistem sudah menggunakan batas panjang yang lebih besar.');
        }
        return $content;
    }

    /**
     * Analyze student performance
     */
    public function analyzeStudentPerformance(array $data): ?string
    {
        $prompt = $this->buildStudentAnalysisPrompt($data);
        return $this->generateText($prompt);
    }

    /**
     * Chat with AI Teaching Assistant
     */
    public function chat($message, $history = [], $context = [])
    {
        $this->resolveSettings();
        
        $systemInstruction = $context['system_instruction'] ?? "Anda adalah asisten guru yang membantu dalam perencanaan pembelajaran.";
        
        // Ensure history is correctly formatted for Gemini
        $contents = is_array($history) ? $history : [];
        
        // Add current user message
        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $message]]
        ];
        
        return $this->callGeminiApi($contents, $this->model, 4096, 0.7, $systemInstruction);
    }

    // =================== PROMPT BUILDERS ===================

    private function buildJournalAnalysisPrompt(array $data): string
    {
        return "Analisis jurnal mengajar berikut dan berikan saran pedagogis:\n\n" .
               "Tanggal: {$data['date']}\n" .
               "Kelas: {$data['class']}\n" .
               "Mata Pelajaran: {$data['subject']}\n" .
               "Materi: {$data['topic']}\n" .
               "Catatan: {$data['notes']}\n\n" .
               "Berikan analisis singkat tentang:\n" .
               "1. Kesesuaian materi dengan kurikulum\n" .
               "2. Saran metode pembelajaran\n" .
               "3. Rekomendasi tindak lanjut";
    }

    private function buildLessonPlanPrompt(array $data): string
    {
        return "Buatkan Rencana Pelaksanaan Pembelajaran (RPP) dengan detail berikut:\n\n" .
               "Mata Pelajaran: {$data['subject']}\n" .
               "Kelas: {$data['class']}\n" .
               "Materi: {$data['topic']}\n" .
               "Alokasi Waktu: {$data['duration']} menit\n" .
               "Kompetensi Dasar: {$data['competency']}\n\n" .
               "Format RPP harus mencakup:\n" .
               "1. Tujuan Pembelajaran\n" .
               "2. Kegiatan Pembelajaran (Pendahuluan, Inti, Penutup)\n" .
               "3. Asesmen\n" .
               "4. Media dan Sumber Belajar";
    }

    private function buildQuizPrompt(array $data): string
    {
        $count = $data['question_count'] ?? 10;
        $type = $data['question_type'] ?? 'pilihan ganda';
        
        return "Buatkan soal {$type} sebanyak {$count} soal untuk:\n\n" .
               "Mata Pelajaran: {$data['subject']}\n" .
               "Kelas: {$data['class']}\n" .
               "Materi: {$data['topic']}\n" .
               "Tingkat Kesulitan: {$data['difficulty']}\n\n" .
               "Format:\n" .
               "- Nomor soal\n" .
               "- Pertanyaan\n" .
               "- Pilihan jawaban (A-D)\n" .
               "- Kunci jawaban\n" .
               "- Pembahasan singkat";
    }

    private function buildHandoutPrompt(array $data): string
    {
        return "Buatkan handout materi pembelajaran untuk:\n\n" .
               "Mata Pelajaran: {$data['subject']}\n" .
               "Kelas: {$data['class']}\n" .
               "Topik: {$data['topic']}\n\n" .
               "Handout harus mencakup:\n" .
               "1. Pengantar materi\n" .
               "2. Penjelasan konsep utama\n" .
               "3. Contoh soal dan pembahasan\n" .
               "4. Rangkuman\n" .
               "5. Latihan soal";
    }

    private function buildWorksheetPrompt(array $data): string
    {
        return "Buatkan Lembar Kerja Peserta Didik (LKPD) untuk:\n\n" .
               "Mata Pelajaran: {$data['subject']}\n" .
               "Kelas: {$data['class']}\n" .
               "Materi: {$data['topic']}\n\n" .
               "LKPD harus berisi:\n" .
               "1. Tujuan pembelajaran\n" .
               "2. Petunjuk kerja\n" .
               "3. Kegiatan/eksperimen\n" .
               "4. Pertanyaan diskusi\n" .
               "5. Kesimpulan";
    }

    private function buildPortfolioPrompt(array $data): string
    {
        $chapterTitles = [
            0 => 'RINGKASAN (ABSTRAK)',
            1 => 'BAB I: PENDAHULUAN',
            2 => 'BAB II: METODE & SUMBER DATA',
            3 => 'BAB III: KONTEKS & STRATEGI PEMBELAJARAN',
            4 => 'BAB IV: HASIL — PENCAPAIAN MATA PELAJARAN',
            5 => 'BAB V: HASIL — KEHADIRAN & KETIDAKHADIRAN',
            6 => 'BAB VI: HASIL — PERMASALAHAN SISWA & DISIPLIN',
            7 => 'BAB VII: PEMBAHASAN — KEBERHASILAN, KEKURANGAN & KELEMAHAN',
            8 => 'BAB VIII: SIMPULAN & RENCANA PERBAIKAN SEMESTER BERIKUTNYA'
        ];

        $focusInstructions = [
            0 => 'RINGKASAN TERSTRUKTUR: latar belakang, tujuan, metode ringkas, temuan utama, kesimpulan, dan keterbatasan.',
            1 => 'FOKUS UTAMA (IMRaD Introduction): konteks dan signifikansi masalah, tujuan pelaporan, identitas guru, mata pelajaran, tahun ajaran, semester, serta ruang lingkup kelas dan siswa. Jangan memuat angka hasil rinci milik Bab IV–VI.',
            2 => 'FOKUS UTAMA (IMRaD Methods + SQUIRE-EDU): desain dan setting pelaporan, partisipan/siswa, instrumen serta ukuran yang dipakai, kriteria ambang, batas replikasi, dan keterbatasan data. Sebutkan dengan bahasa sederhana bahwa laporan disusun dengan bantuan asisten AI Smartty; seluruh angka berasal dari data sekolah yang tercantum di konteks.',
            3 => 'FOKUS UTAMA (intervensi): konteks kurikulum dan strategi yang benar-benar tercatat untuk mata pelajaran ini (program pembelajaran, materi, kesepakatan kelas, jurnal, tugas).',
            4 => 'FOKUS UTAMA (IMRaD Results): sajikan temuan pencapaianMapel dan contohNilai sebagai FAKTA. Sertakan angka absolut di samping setiap persentase. Tabel per kelas dan per topik wajib bila tersedia. Jangan menginterpretasi atau memberi rekomendasi di bab ini — itu milik Bab VII.',
            5 => 'FOKUS UTAMA (IMRaD Results): sajikan absensiSiswa sebagai FAKTA — angka absolut hadir/sakit/izin/alpa, persentase kehadiran, dan rincian siswa dengan ketidakhadiran berulang. Jangan menginterpretasi atau menyarankan tindakan di bab ini.',
            6 => 'FOKUS UTAMA (IMRaD Results): sajikan permasalahanSiswa sebagai FAKTA — jumlah dan poin pelanggaran, catatan siswa, serta daftar nilai di bawah ambang. Nyatakan cakupan lintas mata pelajaran bila berlaku. Jangan menginterpretasi di bab ini.',
            7 => 'FOKUS UTAMA (IMRaD Discussion): ringkas temuan utama TANPA mengulang angka dan tabel rinci Bab IV–VI. Jelaskan keberhasilan, kekurangan, dan kelemahan beserta interpretasinya, keterbatasan data, serta implikasinya bagi praktik pembelajaran. Bedakan secara tegas Fakta dan Interpretasi.',
            8 => 'FOKUS UTAMA (Conclusion + SQUIRE-EDU): simpulkan yang menjawab tujuan Bab I, lalu susun rencana perbaikan semester berikutnya — tujuan, tindakan spesifik, indikator keberhasilan yang terukur dari data yang tersedia, jadwal pemantauan, dan penutup.',
        ];

        $subBabInstructions = [
            0 => 'Latar Belakang; Tujuan; Metode Ringkas; Temuan Utama; Kesimpulan; Keterbatasan',
            1 => 'Konteks dan Signifikansi Pelaporan; Tujuan dan Fokus Pelaporan; Identitas Guru, Mata Pelajaran, dan Periode; Ruang Lingkup Kelas dan Siswa; Sistematika Penyajian Laporan; Hubungan Bab Awal dengan Bab Lain',
            2 => 'Desain dan Ruang Lingkup Pelaporan; Setting Sekolah dan Kelas; Partisipan dan Cakupan Siswa; Instrumen dan Ukuran yang Dipakai; Kriteria Ambang dan Penentuan Temuan; Keterbatasan Data dan Catatan Penggunaan Asisten AI',
            3 => 'Landasan Kurikulum yang Digunakan; Pemetaan Materi dan Komponen Inti; Target Ketercapaian dan Beban Mengajar; Kesepakatan Kelas sebagai Acuan; Jejak Proses dari Jurnal dan Tugas; Penyesuaian Strategi di Lapangan',
            4 => 'Instrumen Penilaian dan Sumber Angka; Profil Nilai Keseluruhan; Pencapaian per Kelas; Pencapaian per Materi atau Topik; Siswa di Bawah Ambang Ketercapaian; Rekapitulasi Angka Tanpa Interpretasi',
            5 => 'Sumber Rekapitulasi Kehadiran; Gambaran Kehadiran Keseluruhan; Rekapitulasi per Jenis Ketidakhadiran; Siswa dengan Ketidakhadiran Berulang; Rincian Kehadiran per Siswa; Batas Cakupan Data Kehadiran',
            6 => 'Sumber Data Permasalahan; Gambaran Pelanggaran dan Poin; Catatan Perkembangan Siswa; Nilai di Bawah Ambang sebagai Permasalahan; Rincian Siswa yang Perlu Perhatian; Cakupan Lintas Mapel dan Batas Data',
            7 => 'Ringkasan Temuan Utama; Keberhasilan yang Terbukti dari Data; Kekurangan pada Pencapaian dan Kehadiran; Kekurangan pada Proses Pembelajaran; Keterbatasan dan Validitas Temuan; Implikasi bagi Praktik Pembelajaran',
            8 => 'Penutup atas Tujuan Pelaporan; Tujuan dan Sasaran Perbaikan; Program Perbaikan Semester Berikutnya; Indikator Keberhasilan yang Terukur; Jadwal Pelaksanaan dan Pemantauan; Penutup',
        ];
        $roman = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII'];

        $title = $chapterTitles[$data['chapter_id']] ?? 'Laporan Portofolio';
        $context = json_encode($data['context'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $focus = $focusInstructions[$data['chapter_id']] ?? 'Pastikan seluruh uraian terbatas pada mata pelajaran yang ditentukan di konteks.';
        $subBab = $subBabInstructions[$data['chapter_id']] ?? 'Gunakan sub-bab yang sesuai dengan judul bab ini.';
        $nomorBab = $roman[$data['chapter_id']] ?? (string) $data['chapter_id'];

        if ((int) $data['chapter_id'] === 0) {
            return "Susunlah RINGKASAN (ABSTRAK) terstruktur untuk Laporan Portofolio Akademik Guru ini.\n\n" .
                   "DATA KONTEKS:\n{$context}\n\n" .
                   "FORMAT WAJIB (abstract terstruktur):\n" .
                   "- Gunakan tepat enam heading Markdown berikut secara berurutan: ## Latar Belakang, ## Tujuan, ## Metode Ringkas, ## Temuan Utama, ## Kesimpulan, ## Keterbatasan.\n" .
                   "- Panjang total seluruh ringkasan 200–250 kata; jangan melebihi 300 kata.\n" .
                   "- Temuan Utama memuat angka absolut dan persentase paling penting dari konteks, tanpa tabel.\n" .
                   "- Kesimpulan singkat menjawab tujuan dan tidak menjanjikan hasil yang belum ada datanya.\n" .
                   "- Keterbatasan hanya mencantumkan keterbatasan yang benar-benar ada di keterbatasanData; bila tidak ada, nyatakan bahwa tidak ada keterbatasan data yang tercatat.\n" .
                   "- Metode Ringkas menyebutkan dengan bahasa sederhana bahwa laporan disusun dengan bantuan asisten AI Smartty dan seluruh angka bersumber dari data sekolah pada konteks.\n" .
                   "- Gunakan istilah, ejaan, nama guru, nama mata pelajaran, tahun ajaran, semester, dan angka yang SAMA PERSIS dengan konteks serta konteksBabLain.\n" .
                   "- JANGAN menampilkan notasi teknis, endpoint, field sistem, atau penanda numerik siswa seperti 'Siswa #1'.\n" .
                   "- Akhiri dengan kalimat lengkap; jangan memotong di tengah kalimat.\n\n" .
                   "HASILKAN HANYA RINGKASAN (ABSTRAK):";
        }

        return "Susunlah konten untuk {$title} dalam sebuah Laporan Portofolio Akademik Guru.\n\n" .
               "DATA KONTEKS GURU & KELAS:\n{$context}\n\n" .
               "STANDAR KELENGKAPAN LAPORAN:\n" .
               "- Bab ini adalah bagian dari laporan 8 bab ditambah satu ringkasan terstruktur, ditargetkan 15–20 halaman A4 secara keseluruhan. Jangan melebihi 20 halaman.\n" .
               "- Panjang bab ini ±900 kata (kisaran 800–1.000 kata). Kembangkan analisis, jangan berhenti pada ringkasan singkat.\n" .
               "- Susun bab ini menjadi tepat 6 sub-bab berurutan. Awali setiap sub-bab dengan heading Markdown berformat persis '## {$nomorBab}.1 Judul', '## {$nomorBab}.2 Judul', sampai '## {$nomorBab}.6 Judul', dengan judul yang diambil dari daftar ini: {$subBab}.\n" .
               "- Jangan menambah, mengurangi, mengganti, atau mengulang judul sub-bab. Setiap heading '## {$nomorBab}.N' wajib diikuti minimal satu paragraf uraian lengkap, bukan hanya daftar pendek.\n" .
               "- Jangan memakai judul sub-bab generik yang sama di semua bab (seperti 'Ringkasan Eksekutif Bab', 'Data & Metode', 'Temuan', 'Analisis', 'Implikasi & Rekomendasi', 'Keterbatasan & Transparansi').\n" .
               "- Akhiri sub-bab terakhir ({$nomorBab}.6) dengan satu paragraf penutup yang menyimpulkan bab ini, sehingga bab berakhir dengan kalimat lengkap.\n" .
               "- Jangan mengakhiri respons di tengah tabel, daftar, atau kalimat yang belum selesai. Tutup setiap tabel dan akhiri setiap paragraf dengan tanda baca.\n" .
               "- FUNGSI IMRaD: Bab I menjelaskan mengapa, Bab II–III menjelaskan bagaimana, Bab IV–VI menyajikan FAKTA apa yang ditemukan, Bab VII menjelaskan apa artinya (INTERPRETASI), Bab VIII menjelaskan apa yang dilakukan berikutnya. Jangan menulis Bab IV–VI seperti Bab VII, dan sebaliknya.\n" .
               "- Bab IV–VI wajib menyertakan angka absolut di samping setiap persentase dan menaruh rincian pada tabel, bukan mengulangnya di narasi.\n" .
               "- Bab VII tidak boleh mengulang angka atau tabel rinci dari Bab IV–VI; cukup merujuk dan menginterpretasi.\n" .
               "- Khusus Bab II, sertakan catatan singkat dengan bahasa sederhana bahwa laporan disusun dengan bantuan asisten AI Smartty dan seluruh angka bersumber dari data sekolah pada konteks.\n" .
               "- Sertakan tabel untuk data numerik dan rincian per kelas/materi bila tersedia.\n" .
               "- Gunakan bahasa laporan formal untuk atasan. JANGAN menampilkan notasi teknis, nama endpoint, atau field sistem (misalnya /classes, /students, /grades, subject_id, API, basis data sistem). Sebut sumber data dengan istilah administrasi sekolah yang wajar.\n" .
               "- Jangan menampilkan penanda numerik seperti 'Siswa #1' atau 'name #1'. Jika nama siswa tidak tersedia, tulis 'nama siswa belum tercatat' disertai NIS bila ada.\n" .
               "- Isi bab harus membahas substansi mata pelajaran, bukan penjelasan tentang sumber data atau cara kerja sistem.\n\n" .
               "KEJUJURAN & TRANSPARANSI:\n" .
               "- Gunakan HANYA angka, nama, tanggal, dan fakta yang ada di DATA KONTEKS. Jangan mengarang data.\n" .
               "- Jika konteks memuat keterbatasanData, nyatakan eksplisit: 'Data tidak tersedia: ...' pada sub-bab yang membahas batas atau validitas data.\n" .
               "- Sub-bab keterbatasan hanya mencantumkan keterbatasan yang benar-benar ada. Jangan menulis kalimat pembelaan umum seperti 'tanpa manipulasi atau estimasi buatan'.\n" .
               "- Bedakan secara tegas Fakta (dari data) dan Interpretasi (analisis Anda).\n" .
               "- Cantumkan sumberData dan periode pada sub-bab yang membahas instrumen, sumber, atau metode.\n\n" .
               "KONSISTENSI ANTAR BAB:\n" .
               "- Konteks memuat konteksBabLain, yaitu ringkasan bab yang sudah disusun. Gunakan istilah, ejaan, nama guru, nama mata pelajaran, tahun ajaran, semester, dan angka yang SAMA PERSIS dengan bab lain. Jika data yang sama muncul kembali, jangan menuliskannya dengan angka atau nama yang berbeda.\n" .
               "- Jangan memakai judul sub-bab yang sama persis dengan sub-bab bab lain. Setiap bab memiliki struktur khas sesuai fungsinya.\n" .
               "- Bila bab lain sudah membahas suatu temuan, bab ini cukup merujuk ringkas ke bab tersebut, bukan mengulang seluruh uraiannya.\n\n" .
               "INSTRUKSI KHUSUS BAB {$data['chapter_id']}:\n" .
               "- {$focus}\n" .
               "- Gunakan data yang ada di konteks untuk memberikan analisis mendalam.\n" .
               "- Gunakan standar Kurikulum Merdeka & BSKAP 2025.\n" .
               "- Tuliskan dalam format Markdown yang rapi dengan heading, bullet points, dan tabel.\n" .
               "- Hubungkan dengan 3 pilar Deep Learning: Mindful, Meaningful, dan Joyful.\n\n" .
               "HASILKAN HANYA ISI KONTEN UNTUK {$title}:";
    }

    private function buildStudentAnalysisPrompt(array $data): string
    {
        return "Analisis performa siswa berikut:\n\n" .
               "Nama: {$data['student_name']}\n" .
               "Kelas: {$data['class']}\n" .
               "Mata Pelajaran: {$data['subject']}\n" .
               "Nilai Rata-rata: {$data['average_score']}\n" .
               "Kehadiran: {$data['attendance']}%\n\n" .
               "Berikan:\n" .
               "1. Analisis performa akademik\n" .
               "2. Identifikasi area yang perlu perbaikan\n" .
               "3. Rekomendasi strategi pembelajaran individual";
    }
}

