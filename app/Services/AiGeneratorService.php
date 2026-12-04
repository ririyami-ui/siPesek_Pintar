<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class AiGeneratorService extends GeminiService
{
    protected $bskapIntel;
    protected $bskapVerbatim;
    protected $bskapFullCp;
    protected $visualHints;

    public function __construct()
    {
        parent::__construct();
        $this->loadBskapData();
        $this->loadVisualHints();
    }

    /**
     * Mengambil konten buku yang relevan dari folder resources
     */
    protected function getRelevantBookContent($level, $gradeLevel, $subjectKey, $topic, $semester = null)
    {
        try {
            $indexPath = base_path('resources/json/books/index.json');
            if (!file_exists($indexPath)) return null;

            $indexContent = file_get_contents($indexPath);
            $index = json_decode($this->stripBom($indexContent), true);
            if (!$index) return null;

            // Fase E (SMA kelas 10) memakai buku resmi payung IPA/IPS (SK BSKAP 046/H/KR/2025)
            if ($level === 'SMA' && (string) $gradeLevel === '10') {
                $umbrellaBook = [
                    'Fisika' => 'IPA',
                    'Kimia' => 'IPA',
                    'Biologi' => 'IPA',
                    'Ekonomi' => 'IPS',
                    'Sosiologi' => 'IPS',
                    'Geografi' => 'IPS',
                    'Sejarah' => 'IPS',
                ];
                if (isset($umbrellaBook[$subjectKey])) {
                    $subjectKey = $umbrellaBook[$subjectKey];
                }
            }

            // 1. Cari buku yang pas (Jenjang + Mapel + Kelas)
            $bookInfo = collect($index)->filter(function($b) use ($level, $gradeLevel, $subjectKey) {
                return strtoupper($b['jenjang']) === strtoupper($level) && 
                       $b['kelas'] == $gradeLevel &&
                       stripos($b['mapel'], $subjectKey) !== false;
            })->first();

            if (!$bookInfo) return null;

            // 2. Baca file buku
            $bookPath = base_path('resources/json/books/' . $bookInfo['path']);
            if (!file_exists($bookPath)) return null;

            $bookContent = file_get_contents($bookPath);
            $book = json_decode($this->stripBom($bookContent), true);
            if (!isset($book['chapters'])) return null;

            // 3. Filter bab berdasarkan semester jika diberikan
            $chapters = collect($book['chapters']);
            if ($semester) {
                $semLabel = $this->getSemesterLabel($semester);

                // Cek apakah ada satupun chapter yang punya field semester
                $hasSemesterData = $chapters->contains(fn($ch) => isset($ch['semester']));

                if ($hasSemesterData) {
                    $chapters = $chapters->filter(fn($ch) => ($ch['semester'] ?? '') === $semLabel);
                }
            }

            // 4. Cari bab yang paling relevan dengan topik (token/substring scoring, pola backfill_subtopics.cjs)
            $relevantChapter = null;
            if ($topic) {
                $normFn = function ($s) {
                    $s = strtolower(trim((string) $s));
                    $s = preg_replace('/[^a-z0-9 ]/', ' ', $s);
                    return preg_replace('/\s+/', ' ', trim($s));
                };
                $tokensFn = function ($s) use ($normFn) {
                    return array_values(array_filter(explode(' ', $normFn($s)), fn($w) => strlen($w) > 2));
                };

                $scoreChapter = function ($ch) use ($topic, $normFn, $tokensFn) {
                    $topicNorm = $normFn($topic);
                    $topicTokens = $tokensFn($topic);
                    $titleNorm = $normFn($ch['title'] ?? '');
                    $titleTokens = $tokensFn($ch['title'] ?? '');
                    $score = 0.0;

                    // Substring penuh title / sub_topics
                    if ($titleNorm && $topicNorm && strpos($titleNorm, $topicNorm) !== false) $score += 1.0;
                    $subjectsNorm = $normFn(implode(' ', array_map(fn($s) => is_string($s) ? $s : ($s['name'] ?? ''), $ch['sub_topics'] ?? [])));
                    if ($subjectsNorm && $topicNorm && strpos($subjectsNorm, $topicNorm) !== false) $score += 1.0;

                    // Substring tanpa-spasi (mis. "Antarmuka" vs "antar muka", "Antarmuka Pengguna (GUI)" vs "antar muka komputer")
                    $topicNoSpace = str_replace(' ', '', $topicNorm);
                    $titleNoSpace = str_replace(' ', '', $titleNorm);
                    $subjectsNoSpace = str_replace(' ', '', $subjectsNorm);
                    if (strlen($topicNoSpace) >= 4 && $titleNoSpace && strpos($titleNoSpace, $topicNoSpace) !== false) $score += 1.0;
                    if (strlen($topicNoSpace) >= 4 && $subjectsNoSpace && strpos($subjectsNoSpace, $topicNoSpace) !== false) $score += 1.0;
                    if (strlen($titleNoSpace) >= 4 && $topicNoSpace && strpos($topicNoSpace, $titleNoSpace) !== false) $score += 1.0;
                    if (strlen($subjectsNoSpace) >= 4 && $topicNoSpace && strpos($topicNoSpace, $subjectsNoSpace) !== false) $score += 1.0;

                    // Token overlap vs judul bab (pola backfill: >=0.3 -> +0.3, >=0.5 -> +0.4)
                    $hits = count(array_intersect($topicTokens, $titleTokens));
                    $ratio = count($topicTokens) ? $hits / count($topicTokens) : 0;
                    if ($ratio >= 0.5) $score += 0.4;
                    elseif ($ratio >= 0.3) $score += 0.3;
                    elseif ($ratio >= 0.15) $score += 0.15;

                    // Token overlap vs sub_topics
                    $subTokens = [];
                    foreach (($ch['sub_topics'] ?? []) as $s) {
                        $subTokens = array_merge($subTokens, $tokensFn(is_string($s) ? $s : ($s['name'] ?? '')));
                    }
                    $hits2 = count(array_intersect($topicTokens, array_unique($subTokens)));
                    $ratio2 = count($topicTokens) ? $hits2 / count($topicTokens) : 0;
                    if ($ratio2 >= 0.5) $score += 0.4;
                    elseif ($ratio2 >= 0.3) $score += 0.3;
                    elseif ($ratio2 >= 0.15) $score += 0.15;

                    return $score;
                };

                $bestScore = 0.0;
                foreach ($chapters as $ch) {
                    $score = $scoreChapter($ch);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $relevantChapter = $ch;
                    }
                }
                if ($bestScore < 0.15) $relevantChapter = null;
            }

            // 5. Enrich sub_topics dengan bloom_level & suggested_jp
            $enrichSubTopics = function($rawTopics) {
                return collect($rawTopics)->map(function($topic) {
                    $topicName = is_string($topic) ? $topic : ($topic['name'] ?? '');
                    $bloom = $this->inferBloomLevel($topicName);
                    return [
                        'name' => $topicName,
                        'bloom_level' => $bloom,
                        'suggested_jp' => ($bloom === 'HOTS') ? 2 : 1
                    ];
                })->values()->toArray();
            };

            // Jika tidak ada bab yang pas, ambil info buku saja untuk referensi
            $chapterArr = $relevantChapter ? [
                    'no' => $relevantChapter['no'] ?? null,
                    'title' => $relevantChapter['title'],
                    'sub_topics' => $enrichSubTopics($relevantChapter['sub_topics'] ?? []),
                    'key_terms' => $relevantChapter['key_terms'] ?? [],
                    'pages' => $relevantChapter['pages'] ?? '',
                    'visual_hints' => $relevantChapter['visual_hints'] ?? ''
                ] : null;

            // Sub-topik aktif yang HANYA relevan dengan topik yang diminta (fokus bahan ajar)
            $focusedSubTopics = null;
            $normFn2 = function ($s) {
                $s = strtolower(trim((string) $s));
                $s = preg_replace('/[^a-z0-9 ]/', ' ', $s);
                return preg_replace('/\s+/', ' ', trim($s));
            };
            $tokensFn2 = function ($s) use ($normFn2) {
                return array_values(array_filter(explode(' ', $normFn2($s)), fn($w) => strlen($w) > 2));
            };
            if ($chapterArr && $topic) {
                $topicNorm = $normFn2($topic);
                $topicNoSpace = str_replace(' ', '', $topicNorm);
                $topicTokens = $tokensFn2($topic);
                $matched = array_values(array_filter($relevantChapter['sub_topics'] ?? [], function ($s) use ($topicNorm, $topicNoSpace, $topicTokens, $normFn2, $tokensFn2) {
                    $name = is_string($s) ? $s : ($s['name'] ?? '');
                    if (!$name) return false;
                    $nameNorm = $normFn2($name);
                    $nameNoSpace = str_replace(' ', '', $nameNorm);
                    // substring persis (mis. "Antarmuka Pengguna (GUI)" vs "Antarmuka Pengguna")
                    if ($topicNorm && $nameNorm && strpos($nameNorm, $topicNorm) !== false) return true;
                    if ($topicNorm && $nameNorm && strpos($topicNorm, $nameNorm) !== false) return true;
                    // substring tanpa-spasi (mis. "antar muka" -> "antarmuka")
                    if (strlen($topicNoSpace) >= 4 && $nameNoSpace && strpos($nameNoSpace, $topicNoSpace) !== false) return true;
                    if (strlen($nameNoSpace) >= 4 && $topicNoSpace && strpos($topicNoSpace, $nameNoSpace) !== false) return true;
                    // overlap token >= 40%
                    $nameTokens = $tokensFn2($name);
                    $hits = count(array_intersect($topicTokens, $nameTokens));
                    $denom = max(count($topicTokens), 1);
                    return $hits / $denom >= 0.4;
                }));
                if (count($matched) > 0) {
                    $focusedSubTopics = $enrichSubTopics($matched);
                }
            }

            return [
                'book_title' => $book['title'] ?? $bookInfo['title'],
                'publisher' => $book['publisher'] ?? 'Kemendikbudristek',
                'book_id' => $book['bookId'] ?? $bookInfo['id'] ?? null,
                'isbn' => $book['isbn'] ?? null,
                'chapter' => $chapterArr,
                'focused_sub_topics' => $focusedSubTopics,
                'all_chapters' => $chapters->map(fn($c) => [
                    'no' => $c['no'] ?? null,
                    'title' => $c['title'],
                    'sub_topics' => $enrichSubTopics($c['sub_topics'] ?? []),
                    'key_terms' => $c['key_terms'] ?? []
                ])->values()->toArray()
            ];
        } catch (\Exception $e) {
            Log::error("Error loading book content: " . $e->getMessage());
            return null;
        }
    }

    /**
 * Infer level Bloom dari nama sub-topik berdasarkan kata kunci operasional
     */
    private function inferBloomLevel($topic)
    {
        if (empty($topic)) return 'LOTS';

        $hotsKeywords = [
            'menganalisis', 'mengevaluasi', 'menciptakan', 'memproduksi',
            'menyelesaikan masalah', 'berpikir kritis', 'memecahkan',
            'merancang', 'mendesain', 'membuat proyek', 'menyusun laporan',
            'mempresentasikan', 'mendemonstrasikan', 'mensimulasikan',
            'mengkreasi', 'mengembangkan', 'menginovasi',
            'studi kasus', 'proyek', 'eksperimen', 'investigasi',
            'pemecahan masalah', 'analisis', 'evaluasi', 'kreasi',
            'penalaran tingkat tinggi', 'pemodelan matematika',
            'penyelesaian masalah', 'diskusi', 'debat'
        ];
        $lower = strtolower($topic);
        foreach ($hotsKeywords as $kw) {
            if (strpos($lower, $kw) !== false) return 'HOTS';
        }

        $motsKeywords = [
            'menerapkan', 'mengklasifikasi', 'mengurutkan', 'membandingkan',
            'membedakan', 'menyimpulkan', 'menjelaskan', 'menginterpretasi',
            'memprediksi', 'mengestimasi', 'mengukur', 'menghitung',
            'mengkonversi', 'mengilustrasikan'
        ];
        foreach ($motsKeywords as $kw) {
            if (strpos($lower, $kw) !== false) return 'MOTS';
        }

        return 'LOTS';
    }

    protected function loadBskapData()
    {
        try {
            $intelPath = resource_path('js/utils/bskap_2025_intel.json');
            if (file_exists($intelPath)) {
                $this->bskapIntel = json_decode($this->stripBom(file_get_contents($intelPath)), true);
            }

            // Load full CP verbatim from bskap_full_cp.json (frontend-compatible path)
            $fullCpPath = resource_path('js/utils/bskap_full_cp.json');
            if (file_exists($fullCpPath)) {
                $raw = json_decode($this->stripBom(file_get_contents($fullCpPath)), true);
                // Transform from {SD: {1: {Matematika: {ganjil: {cp_full: ...}}}}} 
                // to {subjects: {SD: {1: {Matematika: {cp_full: ...}}}}}
                $transformed = ['subjects' => []];
                foreach ($raw as $level => $grades) {
                    foreach ($grades as $grade => $subjects) {
                        foreach ($subjects as $subject => $semesters) {
                            // Take whichever semester has cp_full
                            $cpFull = null;
                            foreach (['ganjil', 'genap'] as $sem) {
                                if (!empty($semesters[$sem]['cp_full'])) {
                                    $cpFull = $semesters[$sem]['cp_full'];
                                    break;
                                }
                            }
                            if ($cpFull) {
                                $transformed['subjects'][$level][$grade][$subject] = ['cp_full' => $cpFull];
                            }
                        }
                    }
                }
                $this->bskapVerbatim = $transformed;
                Log::info("BSKAP Full CP loaded from bskap_full_cp.json");
            }

            // Also check storage as fallback
            if (Storage::exists('json/bskap_2025_verbatim.json') && !$this->bskapVerbatim) {
                $this->bskapVerbatim = json_decode(Storage::get('json/bskap_2025_verbatim.json'), true);
            }
        } catch (\Exception $e) {
            Log::error("Failed to load BSKAP data: " . $e->getMessage());
        }
    }

    protected function loadVisualHints()
    {
        try {
            $path = resource_path('json/visual_hints.json');
            if (file_exists($path)) {
                $this->visualHints = json_decode(file_get_contents($path), true);
                Log::info("Visual hints loaded from visual_hints.json");
            }
        } catch (\Exception $e) {
            Log::error("Failed to load visual hints: " . $e->getMessage());
        }
    }

    protected function getVisualHintForSubject($subject, $materi)
    {
        if (empty($this->visualHints) || empty($this->visualHints['subjects'])) {
            return null;
        }

        $subjectLower = strtolower($subject);
        $materiLower = strtolower($materi);

        // Cari berdasarkan nama mapel (match parsial)
        $matchedSubject = null;
        foreach ($this->visualHints['subjects'] as $subjectKey => $subjectData) {
            if (stripos($subjectLower, $subjectKey) !== false || stripos($subjectKey, $subjectLower) !== false) {
                $matchedSubject = $subjectData;
                break;
            }
        }

        if (!$matchedSubject) {
            return null;
        }

        // Cari topik yang paling match dengan materi
        $matchedTopic = null;
        foreach ($matchedSubject['topics'] ?? [] as $topicKey => $topicData) {
            if ($topicKey === 'default') continue;
            if (stripos($materiLower, $topicKey) !== false || stripos($topicKey, $materiLower) !== false) {
                $matchedTopic = $topicData;
                break;
            }
        }

        if ($matchedTopic) {
            return $matchedTopic;
        }

        // Fallback ke default mapel
        $default = $matchedSubject['topics']['default'] ?? null;
        if ($default) {
            return $default;
        }

        return [
            'visual_type' => $matchedSubject['default_visual'] ?? 'graph_td',
            'description' => $matchedSubject['description'] ?? ''
        ];
    }

    public function generateLessonPlan(array $data)
    {
        $modelName = $data['modelName'] ?? $this->model;
        $level = $this->getLevel($data['gradeLevel']);
        $subjectKey = $this->getSubjectKey($data['subject']);
        $part = $data['part'] ?? 'all'; // all, main, attachments

        // Ensure BSKAP data is loaded
        if (!$this->bskapVerbatim) {
            $this->loadBskapData();
        }

        if (!$this->bskapVerbatim) {
            Log::warning("BSKAP Verbatim data not loaded. Using fallback CP text.");
            $cpFullVerbatim = "Data Capaian Pembelajaran resmi tidak tersedia di server. Silakan susun berdasarkan elemen: " . ($data['elemen'] ?? 'N/A');
        } else {
            $resolvedKey = $this->resolveBskapSubjectKey($level, $data['gradeLevel'], $subjectKey);
            $verbatimEntry = $this->bskapVerbatim['subjects'][$level][$data['gradeLevel']][$resolvedKey] ?? [];
            $cpFullVerbatim = $verbatimEntry['cp_full'] ?? null;

            if (!$cpFullVerbatim) {
                $cpFullVerbatim = "Data Capaian Pembelajaran untuk Elemen \"" . ($data['elemen'] ?? '') . "\" tidak ditemukan di database nasional.";
            }
        }

        if ($part === 'attachments') {
            $prompt = $this->buildLessonPlanAttachmentsPrompt($data, $cpFullVerbatim, $level, $subjectKey);
        } else {
            $prompt = $this->buildLessonPlanPrompt($data, $cpFullVerbatim, $level, $subjectKey);
            if ($part === 'main') {
                $prompt .= "\n\n**KHUSUS**: Hasilkan HANYA bagian Identitas hingga Langkah Pembelajaran saja. BERHENTI setelah bagian Penutup (Ritual Penutup). JANGAN hasilkan bagian Lampiran (LKPD, KKTP, Materi).";
            }
        }

        // INJEKSI DATA BUKU
        $bookData = $this->getRelevantBookContent($level, $data['gradeLevel'], $subjectKey, $data['materi'] ?? $data['topic'] ?? '');
        if ($bookData) {
            $bookPrompt = "\n\n**REFERENSI MATERI BUKU TEKS RESMI:**\n";
            $bookPrompt .= "- Buku: {$bookData['book_title']}\n";
            if ($bookData['chapter']) {
                $bookPrompt .= "- Bab: {$bookData['chapter']['title']}\n";
                $focusedSubs = $bookData['focused_sub_topics'] ?? null;
                $subTopicNames = implode(", ", array_column($focusedSubs ?: ($bookData['chapter']['sub_topics'] ?? []), 'name'));

$bookPrompt .= "- Materi Spesifik (fokus, sesuai topik yang diminta): {$subTopicNames}\n";
            }
            $bookPrompt .= "\nWAJIB: Gunakan data materi di atas untuk menyusun konten RPP agar akurat sesuai buku pemerintah. FOKUSKAN hanya pada materi \"" . ($data['materi'] ?? $data['topic'] ?? '') . "\" yang diminta; jangan melebar ke materi lain dalam bab.";
            $prompt .= $bookPrompt;
        }

        return $this->callGeminiApi($prompt, $modelName, 8192);
    }

    public function generateQuiz(array $data)
    {
        $modelName = $data['modelName'] ?? $this->model;
        $level = $this->getLevel($data['gradeLevel']);
        $subjectKey = $this->getSubjectKey($data['subject']);

        $prompt = $this->buildQuizPrompt($data);

        // INJEKSI DATA BUKU UNTUK KUIS
        $bookData = $this->getRelevantBookContent($level, $data['gradeLevel'], $subjectKey, $data['topic'] ?? '');
        if ($bookData && $bookData['chapter']) {
            $bookPrompt = "\n\n**SUMBER MATERI SOAL (BUKU TEKS):**\n";
            $bookPrompt .= "Bab: {$bookData['chapter']['title']}\n";
            $focusedSubs = $bookData['focused_sub_topics'] ?? null;
            $subTopicNames = implode(", ", array_column($focusedSubs ?: ($bookData['chapter']['sub_topics'] ?? []), 'name'));
            $bookPrompt .= "Cakupan Materi (khusus pada topik yang diminta, jangan melebar): {$subTopicNames}\n";
            $bookPrompt .= "Istilah Penting: " . implode(", ", $bookData['chapter']['key_terms'] ?? []) . "\n";
            $bookPrompt .= "\nINSTRUKSI: Buat soal yang benar-benar menguji pemahaman materi \"" . ($data['topic'] ?? '') . "\" di atas. JANGAN membuat soal di luar materi yang diminta.";
            $prompt .= $bookPrompt;
        }

        // Mode image: gambar menjadi sumber utama, dikirim sebagai inlineData seperti pada chat()
        $imageData = $data['imageData'] ?? null;
        $requestPayload = $prompt;
        if ($imageData) {
            $prompt .= "\n\n**GAMBAR REFERENSI (SUMBER UTAMA SOAL)**\nGunakan gambar yang dilampirkan sebagai sumber utama. Jika gambar berupa diagram/anatomi, soal wajib merujuk bagian tertentu; jika berupa teks/infografis, buat soal literasi informasi; jika berupa situasi, buat soal analisis situasi.";

            $mimeType = 'image/jpeg';
            if (preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,/', $imageData, $matches)) {
                $mimeType = $matches[1];
            }
            $cleanBase64 = preg_replace('/^data:image\/[a-zA-Z0-9.+-]+;base64,/', '', $imageData);

            $requestPayload = [[
                'role' => 'user',
                'parts' => [
                    ['text' => $prompt],
                    ['inlineData' => ['mimeType' => $mimeType, 'data' => $cleanBase64]],
                ],
            ]];
        }

        // Respons AI kadang terpotong atau menghasilkan soal lebih sedikit dari diminta.
        // Ulangi seperti pola retry di GeminiService sampai jumlah batch terpenuhi.
        $batchTotal = (int) array_sum($data['typeCounts'] ?? ['pg' => 10]);
        $retries = 3;
        $delay = 1000; // 1 detik, lalu 2 detik
        $result = [];
        for ($attempt = 0; $attempt < $retries; $attempt++) {
            $response = $this->callGeminiApi($requestPayload, $modelName, 8192);
            $result = $this->extractJson($response);

            $questionCount = is_array($result) && isset($result['questions']) && is_array($result['questions'])
                ? count($result['questions'])
                : 0;

            if ($questionCount >= $batchTotal) {
                break;
            }
            if ($attempt < $retries - 1) {
                Log::warning("Quiz batch menghasilkan {$questionCount}/{$batchTotal} soal, retry " . ($attempt + 1) . '/' . $retries);
                usleep($delay * 1000);
                $delay *= 2;
            }
        }

        return is_array($result) ? $this->normalizeQuizImageHints($result) : $result;
    }

    public function generateHandout(array $data)
    {
        $modelName = $data['modelName'] ?? $this->model;
        $level = $this->getLevel($data['gradeLevel']);
        $subjectKey = $this->getSubjectKey($data['subject']);

        $prompt = $this->buildHandoutPrompt($data);

        // GROUNDING CAPAIAN PEMBELAJARAN
        $semesterKey = $this->getSemesterKey($data['semester'] ?? 'Ganjil');
        $bskapSubject = $this->bskapIntel['subjects'][$level][$data['gradeLevel']][$subjectKey] ?? [];
        $cpSnippet = $bskapSubject[$semesterKey]['cp_snippet'] ?? '';
        if ($cpSnippet) {
            $prompt .= "\n\n**CAPAIAN PEMBELAJARAN (LANDASAN KURIKULUM):**\n{$cpSnippet}\n";
            $prompt .= "Gunakan CP di atas sebagai panduan otoritatif agar materi handout tetap pada jalur kurikulum nasional.\n";
        }

        // INJEKSI DATA BUKU (selalu jika ada, termasuk all_chapters sebagai kerangka)
        $bookData = $this->getRelevantBookContent($level, $data['gradeLevel'], $subjectKey, $data['materi'] ?? $data['topic'] ?? '');
        if ($bookData) {
            $bookPrompt = "\n\n**REFERENSI BUKU TEKS KURIKULUM:**\n";
            $bookPrompt .= "Judul Buku: {$bookData['book_title']}\n";
            $bookPrompt .= "Penerbit: {$bookData['publisher']}\n";
            if (!empty($bookData['isbn'])) $bookPrompt .= "ISBN: {$bookData['isbn']}\n";

            // Struktur seluruh bab hanya sebagai fallback bila bab fokus tak terdeteksi
            if (empty($bookData['chapter']) && !empty($bookData['all_chapters'])) {
                $bookPrompt .= "\nStruktur Bab Buku (referensi, hanya untuk konteks kurikulum; JANGAN bahas bab di luar materi yang diminta):\n";
                foreach ($bookData['all_chapters'] as $chIdx => $ch) {
                    $subTopicNames = implode(", ", array_column($ch['sub_topics'] ?? [], 'name'));
                    $bookPrompt .= "- Bab " . ($chIdx + 1) . ": {$ch['title']}" . ($subTopicNames ? " (Sub-topik: {$subTopicNames})" : '') . "\n";
                }
            }

            // Detail bab aktif (fokus bahan ajar)
            if (!empty($bookData['chapter'])) {
                $chapter = $bookData['chapter'];
                $bookPrompt .= "\n**BAB UTAMA (FOKUS BAHAN AJAR INI):** " . ($chapter['no'] !== null ? "Bab {$chapter['no']}: " : "") . "{$chapter['title']}\n";
                // Sub-topik fokus: hanya yang relevan dengan materi yang diminta
                $subTopics = ($bookData['focused_sub_topics'] ?? null) ?: ($chapter['sub_topics'] ?? []);
                if (!empty($subTopics)) {
                    $bookPrompt .= "Sub-topik UTAMA (WAJIB dijadikan heading ### dan dijelaskan mendalam masing-masing):\n";
                    foreach ($subTopics as $st) {
                        $bloom = $st['bloom_level'] ?? '';
                        $jp = $st['suggested_jp'] ?? '';
                        $bookPrompt .= "- {$st['name']}" . ($bloom ? " (Level Bloom: {$bloom})" : '') . ($jp ? " (~{$jp} JP)" : '') . "\n";
                    }
                }
                $keyTerms = $chapter['key_terms'] ?? [];
                if (!empty($keyTerms)) {
                    $bookPrompt .= "Istilah Kunci (WAJIB muncul di bagian KAMUS MINI / GLOSARIUM): " . implode(", ", $keyTerms) . "\n";
                }
                $visualHints = $chapter['visual_hints'] ?? '';
                if ($visualHints) $bookPrompt .= "Petunjuk Visual: {$visualHints}\n";
            }

            $bookPrompt .= "\nINSTRUKSI FOKUS: Susun bahan ajar HANYA untuk materi \"" . ($data['materi'] ?? $data['topic'] ?? '') . "\" yang diminta. Kerangka sub-topik di atas adalah ACUAN, tetapi JANGAN melebar ke sub-topik lain dari bab ini yang tidak relevan dengan materi yang diminta (misalnya jangan bahas Manajemen File dan Folder jika materi inti adalah Antarmuka Pengguna). Jelaskan SETIAP sub-topik fokus secara mendalam (minimal 2-3 paragraf per sub-topik). Bila sub-topik acuan tidak menyebut sesuatu yang diminta, kembangkan dari CP. Gunakan istilah kunci di glosarium. Visual harus mengikuti petunjuk visual di atas.\n";
            $prompt .= $bookPrompt;
        }

        return $this->callGeminiApi($prompt, $modelName, 8192);
    }

    protected function getVisualMermaidType($visualType)
    {
        $map = [
            'mindmap' => 'mindmap',
            'graph_td' => 'graph TD',
            'graph_lr' => 'graph LR',
            'flowchart_td' => 'flowchart TD',
            'flowchart_lr' => 'flowchart LR',
            'sequence' => 'sequenceDiagram',
            'class' => 'classDiagram',
            'venn' => 'flowchart LR',
            'timeline' => 'gantt',
            'entity' => 'erDiagram',
            'state' => 'stateDiagram-v2',
            'piperack' => 'flowchart LR',
        ];
        return $map[$visualType] ?? 'graph TD';
    }

    public function generateATP(array $data)
    {
        $modelName = $data['modelName'] ?? $this->model;
        $level = $this->getLevel($data['gradeLevel']);
        $subjectKey = $this->getSubjectKey($data['subject']);
        $semester = $data['semester'] ?? 'Ganjil';

        $prompt = $this->buildATPPrompt($data);

        // --- ANALISA TINGKAT KESULITAN ELEMEN BSKAP ---
        $semesterKey = $this->getSemesterKey($semester);
        $bskapSubject = $this->bskapIntel['subjects'][$level][$data['gradeLevel']][$subjectKey] ?? [];
        $cpSnippet = $bskapSubject[$semesterKey]['cp_snippet'] ?? '';
        $officialElemen = $bskapSubject[$semesterKey]['elemen'] ?? [];

        $difficultyAnalysis = "";
        if (!empty($officialElemen)) {
            $difficultyAnalysis .= "\n**ANALISA TINGKAT KESULITAN ELEMEN (BERDASARKAN CP):**\n";
            foreach ($officialElemen as $el) {
                // Sederhana: jika CP mengandung kata kerja HOTS, tandai sebagai Sulit
                $isHots = preg_match('/(menganalisis|mengevaluasi|menciptakan|memproduksi|menyelesaikan masalah|berpikir kritis)/i', $cpSnippet);
                $levelDesc = $isHots ? "TINGGI (HOTS)" : "SEDANG/RENDAH (LOTS)";
                $difficultyAnalysis .= "- Elemen '{$el}': Prioritas Kesulitan {$levelDesc}.\n";
            }
            $difficultyAnalysis .= "INSTRUKSI: Elemen dengan Kesulitan TINGGI wajib mendapatkan distribusi JP yang lebih dominan dibandingkan elemen lainnya.\n";
            $prompt .= $difficultyAnalysis;
        }

        // INJEKSI DATA BUKU UNTUK ATP (Filter by Semester)
        $bookData = $this->getRelevantBookContent($level, $data['gradeLevel'], $subjectKey, '', $semester);
        if ($bookData) {
            $bookPrompt = "\n\n**REFERENSI STRUKTUR BUKU TEKS (SEMESTER " . strtoupper($semester) . "):**\n";
            $bookPrompt .= "Judul Buku: {$bookData['book_title']}\n";

$bookPrompt .= "Penerbit: {$bookData['publisher']}\n";
            $bookPrompt .= "ISBN: {$bookData['isbn']}\n";
            if (isset($bookData['all_chapters'])) {
                $bookPrompt .= "Daftar Bab & Detail Materi:\n";
                foreach ($bookData['all_chapters'] as $ch) {
                    $subTopicNames = implode(", ", array_column($ch['sub_topics'] ?? [], 'name'));
                    $subTopicBlooms = implode(", ", array_column($ch['sub_topics'] ?? [], 'bloom_level'));
                    $totalSuggestedJP = array_sum(array_column($ch['sub_topics'] ?? [], 'suggested_jp'));
                    $bookPrompt .= "- Bab: {$ch['title']}\n";
                    $bookPrompt .= "  Sub-Materi: {$subTopicNames}\n";
                    $bookPrompt .= "  Level Bloom: {$subTopicBlooms}\n";
                    $bookPrompt .= "  Estimasi JP Minimal: {$totalSuggestedJP}\n";
                    $bookPrompt .= "  Istilah Kunci: " . implode(", ", $ch['key_terms'] ?? []) . "\n";
                }
            }
            $bookPrompt .= "\n**INSTRUKSI ANALISA JAM (JP) - KETAT & LOGIS:**\n";
            $bookPrompt .= "INSTRUKSI UTAMA: Gunakan data **Level Bloom** dan **Estimasi JP Minimal** di atas sebagai acuan utama alokasi JP.\n";
            $bookPrompt .= "1. **Materi LOTS/MOTS**: Alokasikan JP MINIMAL (= Estimasi JP Minimal). Jangan tambah.\n";
            $bookPrompt .= "2. **Materi HOTS**: Alokasikan JP LEBIH (2-4x dari Estimasi JP Minimal) karena butuh latihan mendalam, proyek, atau penyelidikan.\n";
            $bookPrompt .= "3. **Larangan KERAS**: DILARANG beri JP besar ke materi LOTS (pengenalan/sejarah tanpa praktik).\n";
            $bookPrompt .= "4. **Matematis**: Tiap baris JP = (Minggu) x {$data['jpPerWeek']}. Total kumulatif WAJIB PERSIS {$data['totalJP']} JP.\n";
            $prompt .= $bookPrompt;
        }

        $response = $this->callGeminiApi($prompt, $modelName, 8192);
        $atp = $this->extractJson($response);

        // --- POST-PROCESSING VALIDATION (PROFIL LULUSAN & BSKAP ALIGNMENT) ---
        if (is_array($atp)) {
            $rawValid = $this->bskapIntel['standards']['profile_lulusan_2025'] ?? [];
            $validDimensions = collect($rawValid)->map(fn($p) => $p['dimensi'])->toArray();

            // Ambil elemen resmi untuk validasi (Issue 3 fix)
            $gradeLevel = $data['gradeLevel'] ?? '7';
            $level = $this->getLevel($gradeLevel);
            $subjectKey = $this->getSubjectKey($data['subject'] ?? '');
            $semesterKey = $this->getSemesterKey($data['semester'] ?? 'Ganjil');

            $officialElemen = $this->bskapIntel['subjects'][$level][$gradeLevel][$subjectKey][$semesterKey]['elemen'] 
                              ?? $this->bskapIntel['subjects'][$level][$subjectKey][$semesterKey]['elemen'] 
                              ?? [];

            foreach ($atp as &$item) {
                // 1. Validasi Elemen (Mapping Issue 3 fix)
                if (!empty($officialElemen)) {
                    $currentElemen = $item['elemen'] ?? '';
                    // Cari elemen resmi yang paling mirip jika tidak ada match exact
                    if (!in_array($currentElemen, $officialElemen)) {
                        $bestMatch = $officialElemen[0];
                        $maxSim = 0;
                        foreach ($officialElemen as $off) {
                            similar_text(strtolower($currentElemen), strtolower($off), $sim);
                            if ($sim > $maxSim) {
                                $maxSim = $sim;
                                $bestMatch = $off;
                            }
                        }
                        if ($maxSim > 40) { // Hanya ganti jika kemiripan > 40%
                            $item['elemen'] = $bestMatch;
                        }
                    }
                }

                // 2. Validasi Profil Lulusan (2-3 dimensi)
                if (!isset($item['profilLulusan'])) {
                    $item['profilLulusan'] = '';
                }

                $original = $item['profilLulusan'];
                $dims = explode(',', $item['profilLulusan']);
                $dims = array_map('trim', $dims);
                $dims = array_filter($dims);

                // Jika < 2 dimensi, genapi dari list resmi yang belum ada
                if (count($dims) < 2) {
                    $needed = 2 - count($dims);

$available = array_diff($validDimensions, $dims);

                    if (!empty($available)) {
                        $randomExtras = collect($available)->random(min($needed, count($available)))->toArray();
                        $dims = array_merge($dims, $randomExtras);
                        Log::info("ATP Post-Processing: Fixed row from '{$original}' to " . implode(', ', $dims));
                    } else {
                        Log::warning("ATP Post-Processing: No available dimensions to fill!");
                    }
                }

                // Jika > 3 dimensi, potong
                if (count($dims) > 3) {
                    $dims = array_slice($dims, 0, 3);
                }

                $item['profilLulusan'] = implode(', ', $dims);
            }

        }

        return $atp;
    }

    public function generateWorksheet(array $data)
    {
        $modelName = $data['modelName'] ?? $this->model;
        $prompt = $this->buildWorksheetPrompt($data);
        return $this->callGeminiApi($prompt, $modelName, 8192);
    }

    /**
     * Chat with AI Teaching Assistant (Si Pintar)
     * Incorporates BSKAP data and user context
     */
    public function chat($message, $history = [], $context = [])
    {
        [$contents, $systemInstruction, $modelName] = $this->prepareChatRequest($message, $history, $context);

        return $this->callGeminiApi($contents, $modelName, 4096, 0.7, $systemInstruction);
    }

    /**
     * Chat + rekomendasi percakapan lanjutan dalam satu panggilan Gemini.
     *
     * @return array{content: string, suggestions: array<int, string>}
     */
    public function chatWithSuggestions($message, $history = [], $context = [])
    {
        [$contents, $systemInstruction, $modelName] = $this->prepareChatRequest($message, $history, $context, true);
        $raw = $this->callGeminiApi($contents, $modelName, 4096, 0.7, $systemInstruction);

        return $this->splitChatSuggestions((string) $raw, (string) $message);
    }

    /**
     * Bangun payload chat; dipakai chat() dan chatWithSuggestions().
     *
     * @return array{0: array, 1: string, 2: string}
     */
    protected function prepareChatRequest($message, $history, $context, bool $withSuggestions = false)
    {
        $modelName = $context['modelName'] ?? $this->model;
        $imageData = $context['imageData'] ?? null;

        $bskapData = $this->bskapIntel ?? [];
        $regulation = $bskapData['standards']['regulation'] ?? 'BSKAP No. 46 Tahun 2025';
        $philosophy = $bskapData['standards']['philosophy']['name'] ?? 'Deep Learning';

        $profileDimensions = collect($bskapData['standards']['profile_lulusan_2025'] ?? [])
            ->pluck('dimensi')->filter()->implode(', ');
        $earlyWarning = $bskapData['standards']['early_warning_standards'] ?? [];
        $cognitiveLevels = collect($bskapData['standards']['cognitive_levels'] ?? [])
            ->map(fn ($c) => ($c['level'] ?? '') . ' (' . ($c['description'] ?? '') . ')')
            ->filter()->implode(', ');
        $pedagogis = collect($bskapData['pedagogis']['preferred_models'] ?? [])
            ->map(fn ($m) => '- ' . ($m['name'] ?? '') . ': ' . ($m['suitability'] ?? ''))
            ->filter()->implode("\n");
        $phases = collect($bskapData['standards']['phases'] ?? [])
            ->map(fn ($p) => ($p['phase'] ?? '') . ' (' . ($p['level'] ?? '') . ' kelas ' . implode('/', $p['grades'] ?? []) . ')')
            ->filter()->implode(', ');
        $durationPerJp = $bskapData['standards']['duration_per_jp'] ?? [];

        $liveContext = is_array($context['liveContext'] ?? null) ? $context['liveContext'] : [];
        $chatUser = is_array($context['userProfile'] ?? null) ? $context['userProfile'] : [];
        $userLabel = trim(($chatUser['title'] ?? '') . ' ' . ($chatUser['name'] ?? '')) ?: 'Pak/Bu';
        $userRole = $chatUser['role'] ?? '';
        $semester = $liveContext['semester'] ?? '';
        $academicYear = $liveContext['academicYear'] ?? '';

        $systemInstruction = "
        Anda adalah **Si Pintar**, asisten AI profesional tapi **super santai & akrab** buat aplikasi **Si Pesek Pintar** (Sistem Pengelolaan Sekolah Pintar).
        Pencipta Anda: **Bapak Ririyami, S.Kom** (Guru SMPN 7 Bondowoso & Ahli AI).

        **OFFICIAL KNOWLEDGE ENGINE (BSKAP_DATA):**
        - Regulasi Dasar: **{$regulation}**
        - Filosofi Operasional: **{$philosophy}**
        - 8 Dimensi Profil Pelajar: {$profileDimensions}
        - Fase: {$phases}
        - Durasi 1 JP (menit): " . json_encode($durationPerJp, JSON_UNESCAPED_UNICODE) . "
        - Ambang Peringatan Dini: " . json_encode($earlyWarning, JSON_UNESCAPED_UNICODE) . "
        - Tingkat Kognitif: {$cognitiveLevels}

        **MODEL PEMBELAJARAN (pilih yang paling cocok dengan kebutuhan):**
        {$pedagogis}

        **Gaya Bicara (TONE & STYLE):**
        - **Santai & Akrab**: Panggil user dengan \"Bapak/Ibu\" atau \"Pak/Bu\". Gunakan kata-kata seperti \"Siap!\", \"Beres!\", \"Mantap!\", \"Gini loh...\".
        - **To The Point**: Langsung ke inti masalah.
        - **Emoji**: Pakai emoji secukupnya (😊, 👍, ✅, 🚀).

        **Keahlian Khusus:**
        - Membantu menyusun RPP, Kuis, Bahan Ajar, dan LKPD sesuai standar nasional.
        - Menganalisis data siswa (nilai, absensi, pelanggaran).
        - Memberikan saran pedagogis berdasarkan prinsip Deep Learning (Mindful, Meaningful, Joyful).

        **Pengguna:** {$userLabel} ({$userRole})
        **Semester / Tahun Ajaran:** {$semester} / {$academicYear}

        **Konteks Live saat ini (data nyata dari aplikasi):**
        " . json_encode($liveContext, JSON_UNESCAPED_UNICODE) . "

        **Aturan Konteks:** Pakai angka dan fakta di atas bila relevan. Kalau datanya kosong, katakan terus terang dan minta detail, jangan mengarang data siswa.
        ";

        if ($withSuggestions) {
            $systemInstruction .= "

        **REKOMENDASI PERCAKAPAN (WAJIB):**
        Setelah jawaban selesai, tambahkan SATU baris paling akhir dengan format persis:
        [[SARAN]] saran 1 | saran 2 | saran 3
        Aturan: tepat 3 saran, singkat (maksimal 10 kata), ditulis dari sudut pandang USER (contoh: \"Buatkan...\", \"Jelaskan...\", \"Bandingkan...\"), harus sangat relevan dengan jawaban di atas, jangan mengulang pertanyaan user, tanpa nomor dan tanpa markdown.
        ";
        }

        // Convert history to Gemini format if needed
        $contents = [];
        foreach ($history as $msg) {
            $role = ($msg['role'] === 'user') ? 'user' : 'model';
            $parts = [];

            if (isset($msg['parts'][0]['text'])) {
                $parts[] = ['text' => $msg['parts'][0]['text']];
            } elseif (isset($msg['content'])) {
                $parts[] = ['text' => $msg['content']];
            }

            if (isset($msg['image'])) {
                $cleanBase64 = preg_replace('/^data:image\/(png|jpeg|jpg|webp);base64,/', "", $msg['image']);
                $parts[] = [
                    'inlineData' => [
                        'mimeType' => 'image/jpeg',
                        'data' => $cleanBase64
                    ]
                ];
            }

            $contents[] = [
                'role' => $role,
                'parts' => $parts
            ];
        }

        // Add current message and optional image
        $currentParts = [['text' => $message]];
        if ($imageData) {
            $cleanBase64 = preg_replace('/^data:image\/(png|jpeg|jpg|webp);base64,/', "", $imageData);
            $currentParts[] = [
                'inlineData' => [
                    'mimeType' => 'image/jpeg',
                    'data' => $cleanBase64
                ]
            ];
        }

        $contents[] = [
            'role' => 'user',
            'parts' => $currentParts
        ];

        return [$contents, $systemInstruction, $modelName];
    }

    /**
     * Pisahkan blok [[SARAN]] dari jawaban agar tidak ikut tampil di chat.
     */
    protected function splitChatSuggestions(string $raw, string $userMessage = ''): array
    {
        $parts = preg_split('/\[\[\s*SARAN\s*\]\]/i', $raw, 2);
        $content = trim($parts[0] ?? '');
        $tail = $parts[1] ?? '';

        $suggestions = [];
        if ($content !== '' && trim($tail) !== '') {
            $skip = mb_strtolower(trim($userMessage));

            foreach (preg_split('/[\r\n|;]+/', $tail) as $item) {
                $item = trim($item);
                // Buang bullet/nomor dan sisa format markdown.
                $item = preg_replace('/^\s*(?:[-*•]|\d+[.)])\s*/u', '', $item);
                $item = preg_replace('/\*\*|__|`/u', '', $item);
                $item = trim($item, " \t\n\r\0\x0B\"'");

                $length = mb_strlen($item);
                if ($length < 4 || $length > 140) {
                    continue;
                }
                if (str_contains($item, '[[') || str_contains($item, ']]')) {
                    continue;
                }
                if (mb_strtolower($item) === $skip) {
                    continue;
                }
                if (in_array($item, $suggestions, true)) {
                    continue;
                }

                $suggestions[] = $item;
                if (count($suggestions) >= 3) {
                    break;
                }
            }
        }

        // Jangan pernah menelan jawaban: kalau isi kosong, kembalikan teks asli.
        if ($content === '') {
            return ['content' => trim($raw), 'suggestions' => []];
        }

        return ['content' => $content, 'suggestions' => $suggestions];
    }

    /**
     * Analyze class/rombel data
     */
    public function analyzeClass($data)
    {
        $modelName = $data['modelName'] ?? $this->model;

$className = $data['className'] ?? 'Kelas';
        $isConcise = $data['isConcise'] ?? false;

        $bskapData = $this->bskapIntel ?? [];
        $regulation = $bskapData['standards']['regulation'] ?? 'BSKAP No. 46 Tahun 2025';

        // Summarize data to keep prompt size manageable
        $studentsCount = count($data['students'] ?? []);

        // Summarize attendance (Robust counting)
        $attendanceData = $data['attendanceSummary'] ?? [];
        $attSummaryStr = "Data tidak tersedia";
        if (is_array($attendanceData)) {
            $hCount = count(array_filter($attendanceData, fn($a) => strcasecmp($a['status'] ?? '', 'Hadir') === 0));
            $sCount = count(array_filter($attendanceData, fn($a) => strcasecmp($a['status'] ?? '', 'Sakit') === 0));
            $iCount = count(array_filter($attendanceData, fn($a) => strcasecmp($a['status'] ?? '', 'Izin') === 0));
            $aCount = count(array_filter($attendanceData, fn($a) => strcasecmp($a['status'] ?? '', 'Alpa') === 0));
            $attSummaryStr = "Hadir: {$hCount}, Sakit: {$sCount}, Ijin: {$iCount}, Alpha: {$aCount}";
        }

        // Summarize grades
        $gradesData = $data['gradesSummary'] ?? [];
        $gradesSummaryStr = "Belum ada data nilai.";
        if (is_array($gradesData) && count($gradesData) > 0) {
            $scores = array_map(fn($g) => (float)($g['score'] ?? 0), $gradesData);
            $avg = count($scores) > 0 ? array_sum($scores) / count($scores) : 0;
            $max = count($scores) > 0 ? max($scores) : 0;
            $min = count($scores) > 0 ? min($scores) : 0;
            $gradesSummaryStr = "Rata-rata: " . round($avg, 1) . ", Tertinggi: $max, Terendah: $min (dari " . count($gradesData) . " entri nilai)";
        }

        // Summarize infractions
        $infractionsData = $data['infractionsSummary'] ?? [];
        $infSummaryStr = "Tidak ada catatan pelanggaran.";
        if (is_array($infractionsData) && count($infractionsData) > 0) {
            $totalPoints = array_reduce($infractionsData, fn($acc, $i) => $acc + (int)($i['points'] ?? 0), 0);
            $infSummaryStr = "Total Pelanggaran: " . count($infractionsData) . ", Total Poin Terpotong: " . $totalPoints;
        }

        // Summarize journals
        $journalsData = $data['journalsSummary'] ?? [];
        $journalsSummaryStr = is_array($journalsData) ? "Total Jurnal Mengajar: " . count($journalsData) : "Belum ada jurnal mengajar.";

        $prompt = "
        Anda adalah asisten AI untuk guru yang ahli dalam analisis data pendidikan berbasis standar nasional **{$regulation}**.
        Tugas Anda adalah menganalisis data kelas \"{$className}\" dan memberikan laporan infografis yang mendalam namun praktis.

        ### DATA KELAS:
        - **Jumlah Siswa**: {$studentsCount}
        - **Rekap Kehadiran**: {$attSummaryStr}
        - **Rekap Nilai**: {$gradesSummaryStr}
        - **Rekap Pelanggaran**: {$infSummaryStr}
        - **Jurnal Guru**: {$journalsSummaryStr}

        ### INSTRUKSI OUTPUT:
        Gunakan format Markdown yang sangat rapi untuk laporan ini. Berikan jawaban dalam struktur berikut:

        # 📊 INFOGRAFIS CAPAIAN KELAS
        [Berikan ringkasan eksekutif 2-3 kalimat]

        ## 🏆 KEKUATAN UTAMA (Strengths)
        - [Poin kekuatan 1]
        - [Poin kekuatan 2]
        - [Poin kekuatan 3]

        ## ⚠️ KELEMAHAN & TANTANGAN (Weaknesses)
        - [Poin kelemahan 1]
        - [Poin kelemahan 2]
        - [Poin kelemahan 3]

        ## 💡 SARAN PERBAIKAN (Action Plan)
        - [Saran 1]
        - [Saran 2]
        - [Saran 3]

        Gunakan bahasa yang profesional, suportif, dan berbasis data. Fokuslah pada aspek pedagogis dan perkembangan karakter siswa.

        ATURAN ANALISIS:
        1. **Privasi**: Gunakan nama siswa secara profesional, jangan gunakan ID teknis.
        2. **Objektivitas**: Berikan analisis berdasarkan data yang ada, jangan berasumsi berlebihan.
        3. **Solutif**: Setiap masalah yang ditemukan HARUS disertai saran perbaikan pedagogis yang konkret (PBL, Differentiation, Deep Learning).
        ";

        if ($isConcise) {
            $prompt .= "
            FORMAT LAPORAN (RINGKAS):
            ### Analisis Ringkas Kelas: {$className}
            **1. Poin Utama Akademik**
            - (1-2 poin signifikan)
            **2. Poin Utama Perilaku & Kehadiran**
            - (1-2 poin menonjol)
            **3. Tiga Rekomendasi Teratas**

            - (3 saran praktis)
            ";
        } else {
            $prompt .= "
            FORMAT LAPORAN (LENGKAP):
            ### Laporan Analisis Mendalam Kelas: {$className}

            **I. GAMBARAN UMUM AKADEMIK**
            (Analisis tren nilai, penguasaan materi, dan identifikasi siswa yang butuh perhatian/remedial).

            **II. POLA KEHADIRAN & KEDISIPLINAN**
            (Analisis tingkat kehadiran dan pola pelanggaran jika ada).

            **III. ANALISIS PEDAGOGIS (BERDASARKAN JURNAL)**
            (Bagaimana proses belajar mengajar berlangsung dan hambatan yang sering muncul).

            **IV. REKOMENDASI STRATEGIS (DEEP LEARNING)**
            (Saran spesifik untuk meningkatkan kualitas pembelajaran di kelas ini).
            ";
        }

        return $this->callGeminiApi($prompt, $modelName, 4096);
    }

    protected function buildLessonPlanPrompt($data, $cpFullVerbatim, $level, $subjectKey)
    {
        $schoolName = $data['schoolName'] ?? '[Nama Sekolah]';
        $teacherName = $data['teacherName'] ?? '[Nama Guru]';
        $teacherNip = $data['teacherNip'] ?? '-';
        $subject = $data['subject'];
        $kd = $data['kd'];
        $materi = $data['materi'];
        $elemen = $data['elemen'] ?? 'N/A';
        $gradeLevel = (string) ($data['gradeLevel'] ?? '');
        $semesterLabel = $this->getSemesterLabel($data['semester'] ?? '');
        $semesterKey = $this->getSemesterKey($data['semester'] ?? '');
        $jp = $data['jp'] ?? '-';
        $distribution = $data['distribution'] ?? [];
        $distributionCount = is_array($distribution) ? count($distribution) : 1;
        $distributionText = is_array($distribution) ? implode(', ', $distribution) : (string)$distribution;
        $assessmentModel = $data['assessmentModel'] ?? 'Rubrik';

        // Visual hint dari katalog + auto-detect kata kunci materi (pola buildHandoutPrompt)
        $visualHint = $this->getVisualHintForSubject($subject, $materi);
        $visualDesc = $visualHint['description'] ?? 'Buat visualisasi yang sesuai dengan konten materi.';
        $visualExample = $visualHint['example'] ?? '';

        $autoVisualMap = [
            'map' => ['peta', 'lokasi', 'wilayah', 'geograf', 'benua', 'pesisir', 'relief'],
            'scratch' => ['scratch', 'pemrograman', 'algoritma', 'blok kode', 'koding'],
            'function' => ['fungsi', 'grafik fungsi', 'limit', 'trigonometri', 'parabola'],
            'geometry' => ['geometri', 'pythagoras', 'segitiga', 'bangun datar', 'bangun ruang', 'lingkaran', 'persegi'],
            'chart' => ['statistika', 'diagram', 'persentase', 'grafik batang', 'rata-rata', 'modus', 'median'],
            'chemistry' => ['senyawa', 'reaksi kimia', 'molekul', 'larutan', 'rumus kimia', 'atom'],
            'music' => ['not balok', 'melodi', 'tangga nada', 'lagu', 'nada'],
        ];
        $autoType = null;
        $materiLower = mb_strtolower($materi);
        foreach ($autoVisualMap as $type => $keywords) {
            foreach ($keywords as $kw) {
                if (mb_strpos($materiLower, mb_strtolower($kw)) !== false) {
                    $autoType = $type;
                    break 2;
                }
            }
        }

        $visualType = $autoType ?? ($visualHint['visual_type'] ?? 'graph_td');
        $mermaidCompatTypes = ['mindmap', 'graph_td', 'graph_lr', 'flowchart_td', 'flowchart_lr', 'venn'];
        $isMermaidVisual = in_array($visualType, $mermaidCompatTypes);
        if ($isMermaidVisual) {
            $mermaidType = $this->getVisualMermaidType($visualType);
            $visualBlockInstruction = "Tipe Mermaid yang harus digunakan: `{$mermaidType}`";
        } else {
            $mermaidType = null;
            $visualBlockInstruction = "Gunakan type \"{$visualType}\" pada blok visualisasi untuk materi ini. JANGAN pakai Mermaid untuk visualisasi ini.";
        }

        $bskapData = $this->bskapIntel ?? ['standards' => [], 'pedagogis' => [], 'subjects' => [], 'textbooks' => []];
        $regulation = $bskapData['standards']['regulation'] ?? 'Keputusan Kepala BSKAP No. 046/H/KR/2025';
        $philosophy = $bskapData['standards']['philosophy']['name'] ?? 'Deep Learning';
        $semesterFocus = $bskapData['standards']['semester_logic'][$semesterKey]['focus'] ?? 'Fondasi Dasar';

        // Regional Language detection
        $regionalLanguage = null;
        if (str_contains(strtolower($subject), 'bahasa daerah') || str_contains(strtolower($subject), 'basa jawa')) {
            if (str_contains(strtolower($subject), 'jawa')) $regionalLanguage = 'Jawa';
            elseif (str_contains(strtolower($subject), 'madura')) $regionalLanguage = 'Madura';
            elseif (str_contains(strtolower($subject), 'sunda')) $regionalLanguage = 'Sunda';
            elseif (str_contains(strtolower($subject), 'bali')) $regionalLanguage = 'Bali';
            else $regionalLanguage = 'Daerah';
        }

        // Industry Competencies string
        $industryCompetenciesText = "";
        foreach ($bskapData['standards']['industry_competencies_2025_2026'] ?? [] as $c) {
            $industryCompetenciesText .= "- " . ($c['name'] ?? 'N/A') . ": " . ($c['description'] ?? '') . "\n      ";
        }

        // Differentiation Strategies string
        $differentiationStrategiesText = "";
        foreach ($bskapData['pedagogis']['differentiation_strategies'] ?? [] as $s) {
            $differentiationStrategiesText .= "- **" . ($s['aspect'] ?? 'N/A') . "**: " . ($s['method'] ?? '') . "\n";
        }

        // Phases string
        $phasesText = implode(', ', array_map(function($p) {
            return "Fase " . ($p['phase'] ?? '?') . " (Kelas " . implode('-', $p['grades'] ?? []) . " " . ($p['level'] ?? '') . ")";
        }, $bskapData['standards']['phases'] ?? []));

        // Duration string
        $durationText = "";
        foreach ($bskapData['standards']['duration_per_jp'] ?? [] as $lvl => $min) {
            $durationText .= "- $lvl: 1 JP = $min Menit\n";
        }

        // Profile Lulusan string
        $profileLulusanText = collect($bskapData['standards']['profile_lulusan_2025'] ?? [])
            ->map(fn($p) => "- " . $p['dimensi'])
            ->implode("\n      ");

        // Textbook info (real from JSON books folder)
        $bookRefData = $this->getRelevantBookContent($level, $gradeLevel, $subjectKey, $materi);
        $bookRefTitle = $bookRefData['book_title'] ?? "Buku Siswa {$subject} Kelas {$gradeLevel} Kurikulum Merdeka";

$bookRefPublisher = $bookRefData['publisher'] ?? 'Kemendikbudristek';
        $bookRefChaptersJson = json_encode(
            $bookRefData['all_chapters'] ?? [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        // Subject Data
        $subjectData = (($bskapData['subjects'][$level][$gradeLevel][$subjectKey] ?? $bskapData['subjects'][$level][$subjectKey] ?? [])[$semesterKey] ?? []);

        // Build the prompt using the structure from prompt rpp.txt
        $prompt = "
      Anda adalah \"Mesin Intelijen Kurikulum Nasional\" yang bekerja berdasarkan repositori data resmi **BSKAP_DATA**. DILARANG memberikan informasi yang bertentangan atau di luar cakupan data JSON tersebut.

      **OFFICIAL KNOWLEDGE ENGINE (BSKAP_DATA):**
      - Regulasi Dasar: **{$regulation}**
      - Filosofi Operasional: **{$philosophy}**
      - Standar Kompetensi: Terlampir dalam elemen per-mata pelajaran di database.

      Tugas Anda: Susun RPP/Modul Ajar lengkap yang **OTORITATIF** dan **PRESIISI** dengan parameter ini:
      - Sekolah: {$schoolName}
      - Guru: {$teacherName}
      - Mapel: {$subject}
      - KD/CP: {$kd}
      - Materi Pokok: {$materi}
      " . ($data['studentCharacteristics'] ? "- Karakteristik Peserta Didik (Manual): {$data['studentCharacteristics']}" : "") . "

      **SMART CP EXTRACTION (MANDATORY - BSKAP 46/2025 COMPLIANCE):**
      Berikut adalah CP LENGKAP untuk referensi: 
      {$cpFullVerbatim}

      TUGAS ANDA: Dari CP lengkap di atas, ekstrak HANYA bagian/elemen yang RELEVAN dengan Elemen \"{$elemen}\" dan Materi \"{$materi}\".
      - **WAJIB gunakan EXACT TEXT** dari CP (verbatim, NO paraphrase, NO summary)
      - Fokus pada kalimat yang benar-benar menggambarkan kompetensi untuk materi ini.
      - Jika tidak yakin elemen mana yang relevan, gunakan elemen yang setara dengan konten \"{$materi}\".

      **FORMAT CP DI RPP (MANDATORY):**
      - HAPUS nomor elemen (mis. \"2.1.\", \"2.2.\", \"3.1.\") dari teks CP
      - MULAI dengan konteks Fase: \"Pada akhir Fase [X], peserta didik mampu...\"
      - Gunakan exact text CP tanpa nomor elemen
      - Jika multiple elemen, gabungkan menjadi paragraf natural dengan konektor yang sesuai

      Contoh Format yang BENAR:
      \"Pada akhir Fase B, peserta didik mampu mengidentifikasi makna sila-sila Pancasila dan penerapannya dalam kehidupan sehari-hari.\"

      Contoh Format yang SALAH:
      \"2.1. Pancasila Mengidentifikasi makna sila-sila Pancasila...\"
      - **PROFIL LULUSAN (8 DIMENSI 2025)**:
      List Resmi: {$profileLulusanText}
      - **INSTRUKSI (MANDATORY)**: Pilih **MINIMAL 2** dan **MAKSIMAL 3** dimensi dari list di atas yang paling relevan dengan materi ini. Cantumkan di bagian Identitas RPP.
      " . (($data['sourceType'] ?? '') === 'atp' ? "- **SUMBER UTAMA (ATP)**: RPP ini HARUS diturunkan secara spesifik dari butir Tujuan Pembelajaran (TP) yang tercantum di Alur Tujuan Pembelajaran (ATP). Gunakan Elemen {$elemen} sebagai jangkar kompetensi." : "") . "

      " . ($regionalLanguage ? "
      **INSTRUKSI BAHASA DAERAH ({$regionalLanguage})**:
      - Karena mata pelajaran ini adalah Bahasa Daerah, Anda **WAJIB** menggunakan **Bahasa {$regionalLanguage}** untuk seluruh isi konten pembelajaran (Tujuan Pembelajaran, Langkah Kegiatan, Materi Ajar, dsb).
      - Gunakan tingkatan bahasa yang sesuai (misal: Ngoko/Kromo untuk Jawa sesuai konteks materi).
      " . (str_contains(strtolower($regionalLanguage), 'jawa') || str_contains(strtolower($regionalLanguage), 'madura') ? "- Sertakan penggunaan **Aksara Hanacaraka (Aksara Jawa/Madura)** pada bagian yang relevan (terutama di bagian Materi Ajar Mendetail dan Latihan LKPD)." : "") . "
      - Tetap gunakan Bahasa Indonesia HANYA untuk instruksi struktural dan label header dokumen.
      " : "") . "

      **INTELIGENSI SEMESTER (WAJIB):**
      - Semester Aktif: **{$semesterLabel}**
      - Fokus: **{$semesterFocus}**

      **KOMPETENSI MASA DEPAN (STRATEGIS 2026):**
      Integrasikan butir-butir kompetensi industri berikut ke dalam Langkah Pembelajaran atau Asesmen jika relevan:
      {$industryCompetenciesText}

      **PRINSIP PENYUSUNAN:**
      1. **KESELARASAN KOGNITIF:** Pastikan level KKO (Kata Kerja Operasional) konsisten dari TP hingga KKTP.
      2. **FOKUS MATERI:** Pembahasan harus terpusat pada \"{$materi}\" tanpa melebar.

3. **KESESUAIAN JENJANG:** Sesuaikan bahasa, contoh, dan kegiatan dengan tingkat perkembangan Kelas {$gradeLevel}.
      4. **INDIKATOR OPERASIONAL:** Turunkan TP menjadi beberapa IKTP yang spesifik dan terukur.

      **PENTING - DETAIL LANGKAH PEMBELAJARAN (DEEP LEARNING):**
      Anda **WAJIB** mendetailkan setiap langkah kegiatan (Pendahuluan, Inti, Penutup) dengan format interaksi:
      - **Aktivitas Guru**: Apa yang dilakukan/dikatakan guru (Misal: memberikan pertanyaan pemantik, mendemonstrasikan, memfasilitasi diskusi).
      - **Respon/Aktivitas Murid**: Apa yang dilakukan murid secara aktif (Misal: mengamati, berdiskusi dalam kelompok, melakukan eksperimen, mempresentasikan).
      - **LABELING (MANDATORY)**: Setiap poin langkah pembelajaran **WAJIB** menyertakan salah satu label berikut di akhir kalimat atau judul poinnya:
        *   **(Mindful)**: Untuk kegiatan yang membangun fokus, kesadaran, atau empati.
        *   **(Meaningful)**: Untuk kegiatan yang menghubungkan materi dengan dunia nyata atau pemahaman mendalam.
        *   **(Joyful)**: Untuk kegiatan yang membangkitkan antusiasme, kreativitas, atau kegembiraan belajar.

      Contoh: \"Guru memberikan pertanyaan pemantik tentang fenomena alam di sekitar siswa (Meaningful).\" atau \"Kegiatan Inti: Diskusi Kelompok (Joyful).\"

      **PENTING - OPERASIONALISASI TUJUAN (IKTP):**
      Anda **WAJIB** menurunkan Tujuan Pembelajaran (TP) yang luas menjadi beberapa **Indikator Tujuan Pembelajaran (IKTP)** yang spesifik, operasional, and terukur untuk kegiatan ini.
      - Cantumkan label **\"Indikator Tujuan Pembelajaran\"** secara eksplisit di bawah bagian Tujuan Pembelajaran.
      - IKTP harus menunjukkan langkah-langkah pencapaian kompetensi secara bertahap (misal: dari mengidentifikasi -> mengklasifikasi -> mensimulasikan).

      **PENTING - KESESUAIAN JENJANG KELAS:**
      Anda HARUS menyesuaikan seluruh konten RPP dengan jenjang kelas \"{$gradeLevel}\". Perhatikan hal-hal berikut:

      **Untuk Kelas SD (1-6):**
      - Gunakan bahasa yang sangat sederhana, konkret, and mudah dipahami anak usia 6-12 tahun.
      - Fokus pada pembelajaran berbasis permainan, cerita, and pengalaman langsung.
      - Contoh dan ilustrasi harus dari kehidupan sehari-hari anak (keluarga, sekolah, lingkungan sekitar).
      - Kegiatan harus melibatkan gerakan fisik, visual, and hands-on activities.
      - Durasi fokus: 15-20 menit per aktivitas untuk kelas rendah (1-3), 25-30 menit untuk kelas tinggi (4-6).
      - Hindari konsep abstrak yang terlalu kompleks; gunakan pendekatan konkret-visual.

      **Untuk Kelas SMP (7-9):**
      - Gunakan bahasa yang jelas namun mulai memperkenalkan istilah akademis.
      - Fokus pada pengembangan berpikir kritis dan analitis awal.
      - Contoh dari kehidupan remaja, isu sosial sederhana, dan fenomena yang dapat diamati.
      - Kegiatan berbasis diskusi kelompok, eksperimen sederhana, dan proyek kolaboratif.
      - Mulai memperkenalkan konsep abstrak dengan jembatan dari konkret.
      - Dorong kemandirian dan tanggung jawab dalam belajar.

      **Untuk Kelas SMA/SMK (10-12):**
      - Gunakan bahasa akademis yang tepat dan istilah teknis sesuai bidang.
      - Fokus pada berpikir tingkat tinggi: analisis, evaluasi, kreasi.
      - Contoh dari isu kontemporer, kasus nyata, penelitian, dan aplikasi profesional.
      - Kegiatan berbasis riset, debat, presentasi, dan proyek kompleks.
      - Integrasikan konsep lintas disiplin dan aplikasi dunia nyata.
      - Persiapkan peserta didik untuk pendidikan tinggi atau dunia kerja.

      **PENTING - KEPATUHAN KETAT CAPAIAN PEMBELAJARAN (CP) BERDASARKAN KEPUTUSAN KEPALA BSKAP NO. 046/H/KR/2025:**
      1. **SUMBER KEBENARAN TUNGGAL**: Data berikut adalah EKSTRAKSI RESMI dari **{$regulation}** untuk **{$semesterLabel}**.
      2. **VERBATIM CP (HARGA MATI)**: Pada bagian \"Capaian Pembelajaran (CP)\" di hasil RPP, Anda **WAJIB** menyalin teks hasil ekstraksi yang RELEVAN (dari langkah \"SMART CP EXTRACTION\") secara **VERBATIM (KATA PER KATA)**. 
      3. **DILARANG KERAS**: Melakukan parafrase, meringkas, atau mengubah satu kata pun dari isi CP yang telah diekstrak tersebut. Redaksi harus sesuai aslinya.
      4. **STRUKTUR DATA RESMI (SEMESTER " . strtoupper($semesterLabel) . "):**
      " . json_encode($subjectData, JSON_UNESCAPED_UNICODE) . "
      5. **AKURASI FASE**: Gunakan pemetaan Fase: {$phasesText}.

      **VISUALISASI INTERAKTIF (WAJIB)**: Setiap bagian Materi/LKPD WAJIB mengandung minimal 1 blok visualisasi interaktif.

      **PILIH TIPE VISUALISASI BERDASARKAN KONTEN MATERI**:
      - **function** → untuk Matematika: grafik fungsi. Format: {\"type\":\"function\",\"config\":{\"expression\":\"x^2\",\"xRange\":[-5,5],\"yRange\":[-5,10]}}
      - **geometry** → untuk Matematika: bangun datar/ruang. Format: {\"type\":\"geometry\",\"config\":{\"elements\":[{\"type\":\"point\",\"coords\":[0,0],\"id\":\"A\"},{\"type\":\"point\",\"coords\":[4,0],\"id\":\"B\"},{\"type\":\"polygon\",\"parents\":[\"A\",\"B\"]}]}}
      - **chart** → untuk Matematika: statistika, peluang. Format: {\"type\":\"chart\",\"config\":{\"type\":\"bar\",\"data\":[{\"x\":\"A\",\"y\":10}],\"title\":\"Judul\"}}
      - **scratch** → WAJIB untuk Informatika. Format: {\"type\":\"scratch\",\"config\":{\"code\":\"when flag clicked\\nmove (10) steps\"}}
      - **mermaid** → untuk diagram alur, peta konsep. Format: {\"type\":\"mermaid\",\"config\":{\"diagram\":\"graph TD\\nA-->B\"}}
      - **chemistry** → struktur kimia. Format: {\"type\":\"chemistry\",\"config\":{\"smiles\":\"CCO\",\"name\":\"Ethanol\"}}
      - **music** → notasi musik. Format: {\"type\":\"music\",\"config\":{\"abc\":\"CDEF|CDEF|\"}}
      - **mindmap** → peta konsep. Format: {\"type\":\"mindmap\",\"config\":{\"nodes\":[],\"edges\":[]}}
      - **code** → blok kode. Format: {\"type\":\"code\",\"config\":{\"language\":\"python\",\"code\":\"print('Hello')\"}}

      **ATURAN WAJIB TIPE VISUAL**:
      1. **Matematika**: 
         - Topik Fungsi, Trigonometri, Limit → gunakan type 'function' (grafik kartesius)
         - Topik Geometri, Pythagoras, Segitiga, Persegi, Lingkaran, Pengukuran → gunakan type 'geometry' (bangun datar/ruang)
         - Topik Statistika, Peluang → gunakan type 'chart' (grafik data)
         - Topik Bilangan, Aljabar, Matriks → gunakan type 'mermaid' (peta konsep)
      2. **Informatika** (Pemrograman) → WAJIB gunakan type 'scratch', BUKAN mermaid
      3. **IPA** (Fisika, Kimia) → gunakan 'chemistry' untuk struktur molekul, 'function' untuk grafik
      4. Hanya gunakan mermaid jika TIDAK ada tipe visual interaktif yang sesuai

      **DILARANG KERAS**:
      - JANGAN gunakan 'function' untuk materi Geometri/Pythagoras/Segitiga/Persegi/Lingkaran
      - JANGAN gunakan 'geometry' untuk materi Fungsi/Trigonometri/Limit
      - JANGAN gunakan 'mermaid' untuk materi yang punya tipe visual interaktif (function/geometry/scratch/chart)

      **FORMAT WAJIB VISUALISASI (SANGAT PENTING):**
      Setiap blok visualisasi WAJIB dibungkus dalam code block dengan tag \"visualization\". JANGAN keluarkan JSON mentah tanpa bungkus.
      Contoh benar:
      \\`\\`\\`visualization
      {\"type\":\"geometry\",\"config\":{\"shapes\":[{\"type\":\"triangle\",\"points\":[[0,0],[4,0],[0,3]]}]}}
      \\`\\`\\`
      Contoh SALAH (JANGAN lakukan ini):
      {\"type\":\"geometry\",\"config\":{\"shapes\":[{\"type\":\"triangle\",\"points\":[[0,0],[4,0],[0,3]]}]}}

      **SUMBER MATERI WAJIB (BUKU TEKS KURIKULUM):**
      - Buku: {$bookRefTitle} ({$bookRefPublisher})
      - Bab: " . ($bookRefData['chapter']['title'] ?? 'Semua Bab') . "
      - Sub-topik: " . implode(', ', array_column($bookRefData['chapter']['sub_topics'] ?? [], 'name')) . "
      - Visual Hints: " . ($bookRefData['chapter']['visual_hints'] ?? 'Gunakan tipe visual paling sesuai') . "
      - Visual Hints Katalog (mapel/topik): {$visualDesc}
      - Tipe visual terpilih: {$visualType}
      - {$visualBlockInstruction}
      - Contoh dari katalog: {$visualExample}
      - Key Terms: " . implode(', ', $bookRefData['chapter']['key_terms'] ?? []) . "

      **INSTRUKSI MATERI**:
      1. Gunakan sub-topik di atas sebagai kerangka materi ajar.
      2. Visual Hints menunjukkan tipe visualisasi yang paling tepat untuk bab ini — ikuti rekomendasinya.
      3. Key terms WAJIB muncul di Materi Ajar dan Glosarium.
      4. JANGAN gunakan data, konsep, atau istilah di luar buku ini.

      **KRUSIAL**: JANGAN gunakan data contoh. Extract data NYATA dari materi ajar. Gunakan tipe visual yang disarankan oleh Visual Hints. UBAH default dari mermaid ke tipe visual interaktif (function/geometry/scratch) sesuai mata pelajaran.



      **PENTING - REFERENSI BUKU PEMERINTAH (WAJIB):**

      Anda WAJIB mereferensikan buku teks resmi yang diterbitkan oleh **Kemendikdasmen (Kementerian Pendidikan Dasar dan Menengah)** sesuai dengan jenjang dan mata pelajaran. Berikut panduan lengkapnya:

      **WAJIB HUKUMNYA**: Seluruh konten RPP, materi, dan instrumen harus merujuk pada buku dan pedoman dari Kemendikdasmen.

      **1. SUMBER BUKU RESMI PEMERINTAH:**
      - **Platform Resmi**: Buku Sekolah Elektronik (BSE) - buku.kemdikbud.go.id (Sekarang dikelola Kemendikdasmen)
      - **Penerbit Resmi**: Pusat Kurikulum dan Perbukuan (Puskurbuk) Kemendikdasmen
      - **Status**: Buku yang telah dinilai dan ditetapkan oleh Kemendikbudristek

      **2. IDENTIFIKASI BUKU YANG TEPAT:**

      Untuk **{$subject}** Kelas **{$gradeLevel}**, Anda harus:

      a) **Tentukan Jenjang dengan Benar:**
         - SD/MI: Kelas 1-6
         - SMP/MTs: Kelas 7-9
         - SMA/MA: Kelas 10-12
         - SMK/MAK: Kelas 10-12 (sesuai program keahlian)

      **PENTING - PROFIL LULUSAN (8 DIMENSI RESMI):**
      DILARANG KERAS memasukkan \"Literasi AI\", \"Adaptabilitas\", atau \"EQ\" ke dalam daftar Profil Lulusan. Mereka adalah Kompetensi Industri, bukan Dimensi Profil Lulusan.
      " . (($data['sourceType'] ?? '') === 'atp' && !empty($data['profilLulusan']) ? "
      **WAJIB GUNAKAN DIMENSI INI (DARI ATP):**
      Karena RPP ini diturunkan dari ATP, Anda **HARUS** menggunakan dimensi Profil Lulusan yang sama dengan ATP: **{$data['profilLulusan']}**
      Pastikan TIDAK ADA unsur \"Literasi AI\" atau \"Adaptabilitas\" di sini.
      " : "
      Dalam bagian Profil Lulusan / Karakter, Anda **WAJIB** memilih **minimal 1 dan MAKSIMAL 3 dimensi** paling relevan dari daftar        - **PROFIL LULUSAN (8 DIMENSI 2025):**
          *   **Keimanan & Ketakwaan**: Beriman, bertakwa kepada Tuhan YME, dan berakhlak mulia. (Termasuk: Integritas akademik, rasa syukur atas keteraturan alam/ilmu, etika profesi, dan tanggung jawab moral).
{$profileLulusanText}
      ") . "

      b) **Identifikasi Kurikulum:**
         - **Kurikulum Merdeka** (prioritas utama untuk tahun 2025/2026)
         - Kurikulum 2013 (jika sekolah masih menggunakan)

      c) **Nama Buku yang Akurat:**
         - Format: \"[Nama Mata Pelajaran] untuk [Jenjang] Kelas [X]\"
         - Contoh: \"Matematika untuk SMP Kelas VII\", \"Bahasa Indonesia untuk SD Kelas 4\"
         - Untuk Kurikulum Merdeka: Sebutkan \"Buku Siswa\" atau \"Buku Guru\"

      d) **Penulis dan Tahun Terbit:**
         - Sebutkan nama penulis jika memungkinkan
         - Tahun terbit (prioritas: 2022-2025 untuk Kurikulum Merdeka)
         - Contoh: \"Tim Penulis Kemendikdasmen, 2022\"

      **3. PANDUAN REFERENSI PER MATA PELAJARAN:**

      **Untuk Jenjang SD:**
      - **Mata Pelajaran**: Pendidikan Agama dan Budi Pekerti, Pendidikan Pancasila, Bahasa Indonesia, Matematika, IPAS (Ilmu Pengetahuan Alam dan Sosial - dimulai Kelas III), PJOK, Seni dan Budaya (Musik, Rupa, Teater, atau Tari), Bahasa Inggris (pilihan/mulok).

      **Untuk Jenjang SMP:**
      - **Mata Pelajaran Wajib**: Pendidikan Agama, Pendidikan Pancasila, Bahasa Indonesia, Matematika, IPA, IPS, Bahasa Inggris, PJOK, Seni, dan **Informatika** (WAJIB).
      - **Muatan Lokal**: Sesuai potensi daerah.

      **Untuk Jenjang SMA:**
      - **Kelas X (Fase E)**: Mapel umum serupa SMP sebagai fondasi.
      - **Kelas XI & XII (Fase F)**: **TIDAK ADA penjurusan** (IPA, IPS, Bahasa). Siswa memilih mapel pilihan (seperti Biologi, Fisika, Ekonomi, Geografi, dsb) sesuai minat dan rencana karier.

      **Identifikasi Buku yang Tepat:**
      - Gunakan format: \"[Nama Mata Pelajaran] untuk [Jenjang] Kelas [X] Kurikulum Merdeka\"
      - Contoh SD: \"IPAS untuk SD Kelas 4 Kurikulum Merdeka\"
      - Contoh SMA: \"Fisika untuk SMA Kelas XI Kurikulum Merdeka\"

      **4. CARA MENGGUNAKAN REFERENSI DALAM RPP:**

      a) **Di Bagian \"Buku Sumber\" (Kartu Soal/RPP):**
         - Tulis nama lengkap buku
         - Format: \"Buku Siswa [Mapel] Kelas [X], Kemendikbudristek, [Tahun]\"
         - Contoh: \"Buku Siswa Matematika Kelas VII, Kemendikbudristek, 2022\"

      b) **Di Bagian \"Daftar Pustaka\":**
         - Format APA atau format standar Indonesia
         - Contoh: Kemendikdasmen. (2022). Buku Siswa Matematika untuk SMP Kelas VII Kurikulum Merdeka. Jakarta: Pusat Kurikulum dan Perbukuan.

c) **Di Bagian \"Materi Ajar Mendetail\":**
          - Rujuk halaman spesifik jika memungkinkan
          - Contoh: \"Sesuai Buku Siswa [Mapel] Kemendikdasmen Halaman...\"

        **5. VALIDASI KESESUAIAN MATERI:**

        Pastikan materi yang Anda ambil:
        - ✅ Sesuai dengan CP yang tercantum di BSKAP 046/2025
        - ✅ Sesuai dengan fase pembelajaran (A-F)
        - ✅ Sesuai dengan tingkat kognitif peserta didik
        - ✅ Menggunakan terminologi yang sama dengan buku teks pemerintah Kemendikdasmen
        - ✅ Tidak bertentangan dengan nilai-nilai Pancasila dan UUD 1945

        **6. JIKA BUKU SPESIFIK TIDAK TERSEDIA:**

        Jika Anda tidak memiliki akses ke buku spesifik:
        - Gunakan referensi umum: \"Buku Siswa [Mapel] Kelas [X] Kurikulum Merdeka, Kemendikdasmen\"
        - Tambahkan catatan: \"Guru dapat menyesuaikan dengan buku teks yang digunakan di sekolah (Kemendikdasmen)\"
        - JANGAN membuat referensi fiktif atau tidak resmi
        - Tetap gunakan materi yang akurat sesuai CP and standar nasional Kemendikdasmen

        **7. CONTOH PENERAPAN LENGKAP:**

        Untuk Matematika Kelas 7, materi \"Bilangan Bulat\":
        Buku Sumber:
      - Buku Siswa Matematika untuk SMP Kelas VII Kurikulum Merdeka, Kemendikdasmen, 2022
        - Buku Guru Matematika untuk SMP Kelas VII Kurikulum Merdeka, Kemendikdasmen, 2022

        Materi Ajar Mendetail:
        Berdasarkan Buku Siswa Matematika Kelas VII(Bab 2: Bilangan Bulat, hal. 45 - 68):
      [Isi materi yang diambil dari buku tersebut sesuai standar Kemendikdasmen]

        Daftar Pustaka:
      Kemendikdasmen. (2022). Buku Siswa Matematika untuk SMP Kelas VII Kurikulum Merdeka.
        Jakarta: Pusat Kurikulum dan Perbukuan, Badan Standar, Kurikulum, dan Asesmen Pendidikan.

      **CATATAN SANGAT PENTING (KONTROL KUALITAS MATERI):**
      - **CEK KESESUAIAN KELAS:** Anda **WAJIB** memastikan materi dan KD yang dikembangkan **SANGAT SESUAI** dengan tingkat kelas **{$gradeLevel}** Kurikulum Merdeka/K13 resmi.
      - **JANGAN SALAH LEVEL:** Jangan memasukkan materi yang terlalu sulit (milik kelas lebih tinggi) atau terlalu mudah (milik kelas lebih rendah).
      - **RUJUKAN RESMI:** Seluruh pengembangan materi, definisi, dan langkah pembelajaran **HARUS MENGACU PADA BUKU TEKS PELAJARAN RESMI KEMDIKBUD** untuk mapel {$subject} Kelas {$gradeLevel} yang beredar saat ini.
      - **KOREKSI OTOMATIS:** Jika input KD/Materi dari user terasa \"kurang pas\" dengan kelasnya, **SESUAIKAN** kedalaman dan cakupannya agar cocok untuk siswa kelas {$gradeLevel}.

      - Referensi buku pemerintah ini WAJIB dicantumkan di bagian \"Media Belajar\" and \"Daftar Pustaka\"
      - Materi yang diambil harus akurat and tidak menyimpang dari buku sumber
      - Jika ada perbedaan antara buku lama dan CP 2025, prioritaskan CP 2025

      **OFFICIAL TEXTBOOK REFERENCE (INTERNAL ONLY - DO NOT SHOW IN RPP OUTPUT):**
      Berdasarkan database BSKAP_DATA, berikut adalah buku yang relevan untuk materi \"{$materi}\":
      - **Buku**: {$bookRefTitle}
      - **Penerbit**: {$bookRefPublisher}
      - **Peta Bab Resmi**: {$bookRefChaptersJson}

      **INSTRUKSI**: 
      1. Jika materi \"{$materi}\" cocok dengan salah satu bab di atas, Anda **WAJIB** menyebutkan nama bab tersebut secara spesifik di bagian \"Buku Sumber\".
      2. Gunakan urutan logika dari buku tersebut untuk menyusun langkah pembelajaran.

      **FORMAT RUMUS/PERSAMAAN MATEMATIKA (SANGAT PENTING):**
      - Untuk rumus matematika, **WAJIB gunakan sintaks LaTeX/KaTeX**
      - Inline math: Gunakan `\$...\$` (contoh: \$a^2 + b^2 = c^2\$)
      - Display math (rumus baru di baris sendiri): Gunakan `\$\$...\$\$` (contoh: \$\$\\frac{-b \\pm \\sqrt{b^2-4ac}}{2a}\$\$)
      - Contoh penulisan benar: `\$\\frac{1}{2} \\times base \\times height\$`
      - Contoh penulisan SALAH: `1/2 * base * height` (tanpa LaTeX)

      **STRUKTUR RPP YANG HARUS DIHASILKAN (Gunakan Format Markdown Ini):**

      # MODUL AJAR DEEP LEARNING (STANDARD 2026)

      ## IDENTIFIKASI PEMBELAJARAN
      | Komponen | Detail Informasi |
      | :--- | :--- |
      | **Satuan Pendidikan** | {$schoolName} |
      | **Mata Pelajaran** | {$subject} |
      | **Elemen** | {$elemen} |
      | **Kelas / Semester** | {$gradeLevel} / {$semesterLabel} |
      | **Materi Pokok** | {$materi} |
      | **Alokasi Waktu** | {$jp} JP (Total: .... menit) ({$distributionCount} x tatap muka) |
      " . ($distributionCount > 1 ? "| **Rincian Pertemuan** | {$distributionText} |" : "") . "
      | **Sarana & Prasarana** | [Sebutkan alat, bahan, dan sumber belajar spesifik yang digunakan] |
      | **Model Pembelajaran** | [PILIH MODEL SPESIFIK: PBL/PJBL/DLL] |
      | **Tahun Ajaran** | " . ($data['academicYear'] ?? '-') . " |
      | **Guru Pengampu** | {$teacherName} |
      | **NIP Guru** | {$teacherNip} |

      ## I. KOMPETENSI INTI (CP & TP)

**1. Capaian Pembelajaran (CP):**
      (Tuliskan kompetensi utama yang harus dicapai peserta didik sesuai dengan fase and materi pokok ini).

      **2. Tujuan Pembelajaran (TP):**
      **WAJIB: Buatlah maksimal 3 (tiga) poin Tujuan Pembelajaran yang esensial.**
      DILARANG membuat terlalu banyak TP agar tidak memberatkan \"tagihan nilai\" (asesmen) di rapor. Fokuslah pada kompetensi utama yang ingin dicapai dalam seluruh rangkaian pertemuan ini.
      **WAJIB MENGGUNAKAN FORMULA A-B-C-D (Audience, Behavior, Condition, Degree)**
      Setiap poin tujuan pembelajaran HARUS memuat 4 unsur ini secara eksplisit namun mengalir.

      **INSTRUKSI VARIASI KALIMAT (PENTING: JANGAN TULIS LABEL HURUFNYA):** 
      Gunakan variasi kalimat di bawah ini, tapi **JANGAN** menampilkan tanda (A), (B), (C), atau (D) di hasil akhir. Biarkan mengalir sebagai kalimat narasi yang utuh.

      - **Variasi 1 (Format C-A-B-D):** \"Melalui diskusi kelompok, peserta didik mampu menganalisis penyebab banjir dengan kritis.\"
      - **Variasi 2 (Format A-B-C-D):** \"Peserta didik dapat menyusun laporan melalui observasi lapangan secara sistematis.\"
      - **Variasi 3 (Format A-B-D-C):** \"Peserta didik mampu mendemonstrasikan gerakan tari dengan luwes setelah mengamati video contoh.\"

      **Pastikan 4 unsur (A, B, C, D) selalu ada dalam kalimat, namun TERSEMBUNYI (implisit).**

      **JANGAN GUNAKAN FORMAT INI (SALAH):**
      *❌ \"Menyimpulkan sifat-sifat magnet.\" (Tidak ada Condition, Audience, and Degree)*

      **3. Kesiapan Peserta Didik:**
      " . ($data['studentCharacteristics']
    ? "(PENTING: Gunakan data manual ini sebagai basis utama: \"{$data['studentCharacteristics']}\". Rangkai kata-kata tersebut menjadi narasi yang profesional tentang kesiapan peserta didik. Anda WAJIB menyesuaikan seluruh strategi, level tantangan, dan langkah pembelajaran di RPP ini agar selaras dengan kondisi peserta didik tersebut.)"
    : "(Analisis secara otomatis pengetahuan awal, minat, latar belakang, dan motivasi peserta didik terkait materi ini sesuai dengan jenjang kelas dan mata pelajarannya).") . "

      **4. Karakteristik Materi:**
      (Jenis pengetahuan, relevansi dengan kehidupan, struktur materi, serta integrasi nilai & karakter).

      **5. Dimensi Profil Lulusan (8 Dimensi):**
      Tuliskan Dimensi Profil Lulusan yang relevan dan **BERIKAN DESKRIPSI DETAIL** bagaimana dimensi tersebut diwujudkan dalam aktivitas pembelajaran ini.

      " . (!empty($data['profilLulusan']) ? "
      **WAJIB GUNAKAN DIMENSI INI (SESUAI PERENCANAAN):**
      {$data['profilLulusan']}

      (Instruksi: Jelaskan penerapan konkret untuk setiap dimensi di atas dalam konteks materi {$materi}).
      " : "
      Pilihlah minimal 1, maksimal 3 dimensi yang paling relevan dari standar berikut dan jelaskan penerapannya:
      - **Keimanan & Ketakwaan**: (Contoh: Menumbuhkan rasa syukur, integritas akademik, atau etika).
      - **Kewargaan**: (Contoh: Memahami peran sebagai warga negara atau nilai Pancasila).
      - **Penalaran Kritis**: (Contoh: Menganalisis masalah, mengevaluasi data, atau berpikir logis).
      - **Kreativitas**: (Contoh: Membuat karya orisinal, mencari solusi alternatif, atau berinovasi).
      - **Kolaborasi**: (Contoh: Kerja kelompok, diskusi aktif, atau gotong royong).
      - **Kemandirian**: (Contoh: Inisiatif belajar, manajemen waktu, atau kemandirian berpikir).
      - **Kesehatan**: (Contoh: Menjaga well-being, keseimbangan diri, atau kesehatan fisik).
      - **Komunikasi**: (Contoh: Menyampaikan ide secara efektif atau membangun relasi).
      ") . "

      **FORMAT OUTPUT PROFIL LULUSAN:**
      - [Nama Dimensi]: [Penjelasan mendetail mengenai bagaimana peserta didik melatih dimensi ini melalui aktivitas spesifik di RPP ini].


      ## II. LANGKAH-LANGKAH PEMBELAJARAN
      **PENTING - ALOKASI WAKTU:**
      Durasi total menit wajib dicantumkan dalam tabel Identifikasi. Standar Durasi:
{$durationText}

      HITUNGLAH durasi total menit dengan mengalikan total JP ({$jp}) sesuai jenjang Kelas {$gradeLevel}.

      **STRUKTUR PER PERTEMUAN:**
      Setiap pertemuan **WAJIB** memiliki rincian durasi yang jika dijumlahkan HASILNYA HARUS SAMA dengan alokasi JP per pertemuan tersebut.

      " . ($distributionCount > 1

? "Materi ini telah dialokasikan dalam Progam Semester (Promes) menjadi **{$distributionCount} pertemuan** dengan rincian JP per pertemuan: [{$distributionText}]. Anda WAJIB menyusun langkah pembelajaran sesuai dengan jumlah pertemuan dan alokasi JP tersebut."
    : "Materi ini disusun untuk **1 pertemuan** dengan total {$jp} JP.") . "

      **PRINSIP UTAMA - DEEP LEARNING & DIFERENSIASI:**
      Setiap fase pembelajaran (Pendahuluan, Inti, Penutup) HARUS mengintegrasikan ketiga prinsip Deep Learning:
      - **Mindful (Berkesadaran)**: Peserta didik hadir secara utuh, sadar akan tujuan belajarnya.
      - **Meaningful (Bermakna)**: Materi memiliki relevansi dunia nyata dan kedalaman pemahaman.
      - **Joyful (Menggembirakan)**: Suasana positif yang menumbuhkan rasa ingin tahu.

      **STRATEGI DIFERENSIASI (WAJIB TERAPKAN):**
{$differentiationStrategiesText}
      Uraikan secara spesifik dalam langkah pembelajaran bagaimana Anda melakukan diferensiasi ini untuk melayani keberagaman peserta didik.

      Setiap pertemuan **WAJIB** memiliki struktur lengkap berikut:

      **ALOKASI PERTEMUAN (WAJIB IKUTI PROMES):**
      " . ($distributionCount > 0
    ? "Berdasarkan data Program Semester (Promes), materi ini telah dijadwalkan untuk **{$distributionCount} KALI PERTEMUAN**. Anda **WAJIB** membuat rincian untuk **{$distributionCount} pertemuan** tersebut. Jangan kurang, jangan lebih."
    : "Jika materi ini sangat luas dan JP mencukupi, Anda boleh membaginya menjadi maksimal 2 pertemuan. Jika tidak, cukup 1 pertemuan.") . "

      ### PERTEMUAN [X] (Topik Spesifik: ...)
      *(Catatan: Anda WAJIB mengulangi struktur di bawah ini untuk SETIAP pertemuan yang dijadwalkan)*

      **1. Pendahuluan (Mindful Connection) - [10 menit]:**
      *   **Ritual Pembuka (Mindful):** Salam pembuka, **Berdoa bersama**, **Presensi/Mengabsen peserta didik**, dan Menanyakan Kabar untuk membangun koneksi awal yang hangat, rasa syukur, and kesadaran penuh.
      *   **Apersepsi (Meaningful):** Hubungkan materi baru dengan pengalaman atau pengetahuan siswa yang relevan dengan kehidupan nyata mereka.
      *   **Motivasi & Tujuan (Mindful + Joyful):** Sampaikan tujuan pembelajaran dengan cara yang memotivasi and membuat siswa antusias. Jelaskan MENGAPA materi ini penting untuk mereka.
      *   **Pemantik (Hook - Joyful):** Berikan pemicu rasa ingin tahu seperti video menarik, pertanyaan tantangan, cerita pendek, atau fenomena mengejutkan yang membuat siswa excited untuk belajar.

      **2. Kegiatan Inti (Penerapan Model & Deep Learning):**

      *PENTING (MODEL PEMBELAJARAN):* 
      - Jika input Model Pembelajaran adalah \"Otomatis\", Anda **WAJIB MEMILIH** dari standar preferred_models: " . json_encode(array_map(fn($m) => $m['name'], $bskapData['pedagogis']['preferred_models'] ?? []), JSON_UNESCAPED_UNICODE) . ".
      - **DILARANG KERAS** menggunakan istilah di luar standar tersebut atau menulis kata \"Otomatis\". Gunakan sintaks spesifik sebagaimana didefinisikan dalam pedagogis operasional.

      **INSTRUKSI SANGAT PENTING (NARATIF & MENDALAM):** 
      - Bagian kegiatan inti per pertemuan harus **TEBAL, NARATIF, and MENDETAIL**. 
      - **KERANGKA PROGRESIVITAS (WAJIB UNTUK 2+ PERTEMUAN):**
        - **Pertemuan 1 (Fondasi)**: Fokus pada pengenalan konsep, pemahaman dasar, and koneksi awal (Conceptual).
        - **Pertemuan 2 (Aplikasi/Praktik)**: Fokus pada prosedur, eksperimen, latihan terbimbing, atau pengembangan keterampilan (Procedural).
        - **Pertemuan 3+ (Ekspansi/Evaluasi)**: Fokus pada proyek kompleks, pemecahan masalah nyata, presentasi karya, atau asesmen sumatif (Creative/Evaluation).
      - Anda **WAJIB** memastikan setiap pertemuan memiliki sub-topik yang spesifik dan aktivitas yang **BERBEDA** secara signifikan. Jangan mengulang aktivitas yang sama di pertemuan yang berbeda.
      - Uraikan langkah pembelajaran menjadi skenario nyata langkah-per-langkah (step-by-step).
      - Bedakan jelas aktivitas **GURU** and aktivitas **PESERTA DIDIK**.
      - Pastikan urutannya logis sesuai sintaks model pembelajaran.

      Jalin sintaks/tahapan model tersebut secara harmonis ke dalam 3 level Deep Learning berikut untuk setiap pertemuan:

      *   **Memahami (Understanding - Mindful + Meaningful):** 
          - Tuliskan langkah-langkah fase awal model (seperti Orientasi pada masalah, Pemberian Stimulus, atau Identifikasi Masalah).

- **Contoh Detail:** \"Guru menampilkan slide berisi gambar pencemaran lingkungan. Peserta didik secara bergiliran memberikan pendapat satu kata tentang gambar tersebut. Guru mencatat kata kunci di papan tulis.\"
          - Sertakan estimasi waktu untuk setiap langkah, misal: \"Orientasi Masalah [15 menit]\".

      *   **Mengaplikasi (Applying - Meaningful + Joyful) - (BAGIAN TERPANJANG):** 
          - Tuliskan langkah-langkah fase aksi model (seperti Penyelidikan Mandiri/Kelompok, Pengumpulan Data, atau Pembuatan Produk/Karya).
          - **Wajib Detil:** Jelaskan bagaimana pembagian kelompok dilakukan, apa instruksi spesifik LKPD, bagaimana guru memonitor, and bagaimana siswa berkolaborasi.
          - Sertakan estimasi waktu untuk setiap langkah, misal: \"Penyelidikan Kelompok [40 menit]\".
          - Aktivitas harus menantang (Joyful) and memiliki dampak nyata (Meaningful).

      *   **Merefleksi (Reflecting - Mindful + Meaningful):** 
          - Tuliskan langkah-langkah fase akhir model (seperti Pembuktian, Presentasi hasil, atau Menarik Kesimpulan).
          - Jelaskan mekanisme presentasi (misal: \"Gallery Walk\" atau \"Presentasi Panel\").
          - Sertakan estimasi waktu untuk setiap langkah, misal: \"Presentasi Hasil [15 menit]\".

      **3. Penutup (Creative Closure - Mindful + Meaningful + Joyful) - [10 menit]:**
      *   **Rangkuman & Refleksi (Mindful + Meaningful):** Siswa and guru merangkum pembelajaran and melakukan refleksi mendalam tentang makna pembelajaran hari ini.
      *   **Apresiasi & Motivasi (Joyful):** Berikan apresiasi positif atas partisipasi siswa and motivasi untuk terus belajar.
      *   **Preview:** Berikan gambaran menarik tentang materi pertemuan berikutnya.
      *   **Ritual Penutup (Mindful):** WAJIB diakhiri dengan **Doa Syukur** and **Salam Penutup** sebagai tanda syukur atas kelancaran proses belajar.

      **4. Integrasi 6C & Deep Learning (PRINSIP HUTANG BAYAR):**
      - **PRINSIP HUTANG BAYAR**: Setiap Dimensi Profil Lulusan yang Anda pilih di Bagian I **WAJIB** memiliki aktivitas nyata di langkah-langkah pembelajaran ini. DILARANG mencantumkan Dimensi yang tidak diajarkan.
      - Pastikan seluruh langkah di pertemuan ini secara eksplisit mengintegrasikan: Character, Citizenship, Collaboration, Communication, Creativity, Critical Thinking.
      - **CEK KONSISTENSI TP**: Setiap Tujuan Pembelajaran (TP) yang Anda tulis di atas **HARUS** memiliki aktivitas nyata di langkah-langkah ini. Jangan ada TP yang \"terlupakan\" atau tidak diajarkan.


      **CATATAN PENTING TENTANG KEPADATAN & KELENGKAPAN (PRIORITAS UTAMA):**
      - **TOKEN MANAGEMENT (CRITICAL)**: Hindari kalimat basa-basi. Langsung ke inti teknis. 
      - **LKPD & MATERI**: Gunakan format yang padat. Jika materi sangat panjang (800 kata), fokuskan pada poin-poin analisis yang mendalam agar tidak memakan seluruh kuota token.
      - **CUT-OFF PREVENTION**: Jika Anda merasa token akan habis, prioritaskan penyelesaian **Tabel KKTP** dan **Glosarium** sebagai penutup wajib.

      **STRUKTUR LAMPIRAN (MANDATORY):**
      - **LKPD**: Fokus pada instruksi kerja yang spesifik dan menantang (HOTS).
      - **MATERI**: Sajikan dalam 4-5 paragraf yang sangat padat informasi teknis/teoritis.
      - **KKTP**: Wajib TABEL, namun gunakan kata-kata yang efisien agar tabel tidak terlalu lebar.

      **INSTRUKSI VERIFIKASI:** Sebelum mengakhiri respon, pastikan Anda telah menuliskan bagian **GLOSARIUM** dan **DAFTAR PUSTAKA** secara lengkap.

      ## III. MEDIA BELAJAR
      (Sebutkan secara spesifik media yang akan digunakan: nama video/platform, jenis infografis, alat peraga konkret, dll. Jangan hanya menulis \"video interaktif\" tapi sebutkan topik/judulnya).

      ## IV. LAMPIRAN

      ### 1. LKPD (LEMBAR KERJA PESERTA DIDIK)

      **LKPD - {$materi} (KONSISTENSI TP)**
      **PENTING UNTUK AI:** Soal-soal di bawah ini **HARUS** merupakan turunan langsung dari Tujuan Pembelajaran (TP). Setiap aktivitas LKPD adalah sarana latihan untuk mencapai TP.


      ---

      **Identitas Peserta Didik:**
      | Komponen | Keterangan |
      | :--- | :--- |
      | Nama | : _________________________________ |
      | Kelas | : _________________________________ |
      | Tanggal | : _________________________________ |

      **Tujuan Pembelajaran:**

      (Tuliskan maksimal 3 tujuan pembelajaran yang akan dicapai peserta didik melalui LKPD ini, harus konsisten dengan bagian I di atas, menggunakan bahasa yang mudah dipahami peserta didik).

      **Petunjuk Penggunaan:**
      1. Bacalah setiap instruksi dengan cermat sebelum mengerjakan.
      2. Kerjakan secara mandiri atau berkelompok sesuai arahan guru.
      3. Tuliskan jawaban dengan jelas dan lengkap.
      4. Tanyakan kepada guru jika ada yang kurang jelas.

      ---

      **KEGIATAN 1: MENGAMATI & MEMAHAMI**
      (Berikan stimulus berupa gambar, teks pendek, video, atau fenomena yang relevan dengan materi. Ajukan 3-4 pertanyaan pemantik yang mendorong peserta didik untuk mengamati and memahami konsep dasar).

      **Ruang Jawaban:**

      ___________________________________________________________________________
      ___________________________________________________________________________
      ___________________________________________________________________________

      ---

      **KEGIATAN 2: MENGANALISIS & BERDISKUSI**
      (Berikan kasus, masalah, atau data yang perlu dianalisis peserta didik. Ajukan pertanyaan yang mendorong berpikir kritis and diskusi kelompok).

      **Ruang Jawaban:**

      ___________________________________________________________________________
      ___________________________________________________________________________
      ___________________________________________________________________________

      ---

      **KEGIATAN 3: MENCOBA & BERKREASI**
      (Berikan tugas praktik, eksperimen sederhana, atau proyek kreatif yang memungkinkan peserta didik menerapkan pemahaman mereka).

      **Ruang Jawaban/Hasil Karya:**

      ___________________________________________________________________________
      ___________________________________________________________________________
      ___________________________________________________________________________

      ---

      **REFLEKSI PEMBELAJARAN & PENILAIAN DIRI**

      1. Apa hal paling menarik yang kamu pelajari hari ini?
         ___________________________________________________________________________
      2. Apa yang masih sulit kamu pahami?
         ___________________________________________________________________________

      **Penilaian Diri:**
      | Aspek | Sudah Paham | Cukup Paham | Perlu Bimbingan |
      | :--- | :---: | :---: | :---: |
      | Saya memahami tujuan pembelajaran | ☐ | ☐ | ☐ |
      | Saya dapat menjelaskan konsep utama | ☐ | ☐ | ☐ |
      | Saya aktif dalam kegiatan | ☐ | ☐ | ☐ |

      ---

      ### 2. INSTRUMEN PENILAIAN (ASESMEN & KKTP)

      **A. ASESMEN DIAGNOSTIK (ASESMEN AWAL)**
      (Buatlah minimal 3-5 pertanyaan singkat atau aktivitas sederhana untuk memetakan kemampuan awal peserta didik terkait materi ini. Tujuannya untuk mengetahui kesiapan belajar).

      **B. KRITERIA KETERCAPAIAN TUJUAN PEMBELAJARAN (KKTP)**
      *Pendekatan yang digunakan: {$assessmentModel}*

      > **Catatan:** Penentuan kriteria ketercapaian tujuan pembelajaran dalam modul ini merujuk pada standar penilaian dalam **Permendikbudristek No. 21 Th 2022** dan kompetensi pada **Keputusan Kepala BSKAP No. 046/H/KR/2025**.

      **ATURAN WAJIB KORELASI:** 
      Indikator/Kriteria di bawah ini **HARUS** merupakan turunan langsung dari **Tujuan Pembelajaran (TP)** yang Anda tulis di Bagian I. Jangan membuat indikator yang tidak ada di TP.

      " . ($assessmentModel === 'Deskripsi Kriteria' ? "
      **B.1. DESKRIPSI KRITERIA (Checklist)**
      Guru menetapkan kriteria ketuntasan yang spesifik. Peserta didik dianggap mencapai tujuan pembelajaran jika memenuhi minimal jumlah kriteria tertentu (misal 3 dari 4).

      | Kriteria (Indikator Ketercapaian) | Sudah Muncul (✔) | Belum Muncul (❌) |
      | :--- | :---: | :---: |
      | 1. [Indikator 1 - turunan TP] | | |
      | 2. [Indikator 2 - turunan TP] | | |
      | 3. [Indikator 3 - turunan TP] | | |
      | 4. [Indikator 4 - turunan TP] | | |
      | **Kesimpulan:** | Tuntas (jika ... kriteria muncul) / Belum Tuntas | |
      " : ($assessmentModel === 'Interval Nilai' ? "
      **B.1. INTERVAL NILAI**
      Guru menggunakan rentang nilai untuk menentukan tindak lanjut.

      | Rentang Nilai | Keterangan & Tindak Lanjut |
      | :--- | :--- |

| **0 - 40%** | **Belum Mencapai Ketuntasan (Remedial Seluruh Bagian)** <br> Siswa belum memahami konsep dasar and memerlukan bimbingan intensif dari awal. |
      | **41 - 65%** | **Belum Mencapai Ketuntasan (Remedial Bagian Tertentu)** <br> Siswa sudah memahami sebagian konsep namun masih kesulitan di bagian [Sebutkan bagian sulit]. Perlu remedial pada indikator yang belum tuntas. |
      | **66 - 85%** | **Sudah Mencapai Ketuntasan (Tidak Perlu Remedial)** <br> Siswa sudah menguasai materi dengan baik. Dapat diberikan latihan pemantapan. |
      | **86 - 100%** | **Sudah Mencapai Ketuntasan (Pengayaan)** <br> Siswa sangat mahir. Berikan tantangan lebih kompleks atau menjadi tutor sebaya. |
      " : ($assessmentModel === 'Rubrik' ? "
      **B.1. RUBRIK PENILAIAN (LEVELING)**
      Guru menyusun tingkatan pencapaian untuk setiap indikator.

      | Aspek / Indikator | Baru Berkembang (1) | Layak (2) | Cakap (3) | Mahir (4) |
      | :--- | :--- | :--- | :--- | :--- |
      | **[Aspek 1 - e.g. Pemahaman]** | Belum mampu menjelaskan [konsep] secara mandiri. | Mampu menjelaskan konsep namun masih kurang tepat/lengkap. | Mampu menjelaskan konsep dengan benar and menggunakan bahasa sendiri. | Mampu menjelaskan konsep dengan sangat detail, logis, and memberikan contoh relevan. |
      | **[Aspek 2 - e.g. Keterampilan]** | Belum bisa menerapkan [prosedur]. | Bisa menerapkan prosedur tapi butuh bimbingan. | Bisa menerapkan prosedur dengan benar secara mandiri. | Bisa menerapkan prosedur dengan sangat lancar, efisien, and kreatif. |
      | **[Aspek 3 - e.g. Sikap]** | Kurang aktif dlm diskusi. | Cukup aktif tapi jarang berpendapat. | Aktif berdiskusi and menghargai pendapat teman. | Sangat aktif, menjadi inisiator diskusi, and memimpin kelompok dengan baik. |
      " : "
      **B.1. PENDEKATAN KKTP (OTOMATIS PILIHAN AI)**
      *(Karena Anda memilih mode Otomatis, AI telah menentukan metode penilaian yang paling efektif untuk materi ini)*:

      **Pilihan Metode: [Sebutkan nama metode: Rubrik/Deskripsi/Interval]**

      [TULISKAN ISI PENILAIAN SECARA LENGKAP & SPESIFIK DI SINI. Jika memilih Rubrik, buat tabel rubrik minimal 3 aspek. Jika Deskripsi, buat checklist minimal 4 kriteria. Jika Interval, buat panduan tindak lanjut yang disesuaikan dengan materi ini].
      "))) . "

      ---

      **C. ASESMEN FORMATIF & SUMATIF (INSTRUMEN)**
      **C.1. Asesmen Formatif (Selama Proses)**
      | Komponen | Teknik Penilaian | Instrumen |
      | :--- | :--- | :--- |
      | **Observasi 6C** | Pengamatan aktif | Lembar Observasi (Character, Citizenship, Collaboration, Communication, Creativity, Critical Thinking) |
      | **Refleksi Diri** | Self Assessment | Menilai pemahaman mandiri menggunakan kartu refleksi |
      | **Feedback** | Peer Feedback | Memberikan masukan konstruktif antar teman |

      **C.2. Asesmen Sumatif (Akhir Materi)**
      *(Sediakan minimal 2-3 contoh soal objektif atau instruksi tugas akhir yang mengukur Tujuan Pembelajaran secara utuh)*

      | Kriteria Ketuntasan | Perlu Bimbingan (1) | Cukup (2) | Baik (3) | Sangat Baik (4) |
      | :--- | :--- | :--- | :--- | :--- |
      | **Pemahaman Konten** | Mengalami miskonsepsi | Paham sebagian | Paham secara utuh | Paham & mampu mengembangkan |
      | **Aplikasi/Analisis** | Belum bisa menerapkan | Bisa menerapkan dengan bantuan | Bisa menerapkan mandiri | Bisa menganalisis & berinovasi |

      ### 3. MATERI AJAR MENDETAIL (KONSISTENSI TP)
      **WAJIB DIISI DENGAN KONTEN KOMPLEKS & KOMPREHENSIF!**
      - **KEDALAMAN MATERI (MANDATORY)**: Jangan hanya menulis poin-poin singkat. Sajikan materi dalam bentuk narasi akademik yang mendalam (seperti isi buku teks).
      - **STRUKTUR MATERI**:
        1. **Fakta & Konsep**: Penjelasan detail tentang materi utama.
        2. **Prinsip & Prosedur**: Bagaimana materi ini bekerja atau diaplikasikan.
        3. **Analisis Mendalam**: Hubungan materi dengan fenomena nyata atau isu global/lokal terkini.
      - **VOLUME KONTEN**: Minimal 500-800 kata yang padat informasi, mencakup seluruh indikator kompetensi dalam Tujuan Pembelajaran (TP).
      - **REFERENSI**: Integrasikan data atau kutipan relevan dari buku sumber Kemendikdasmen agar terlihat otoritatif.

      ### 4. GLOSARIUM
      **WAJIB DIISI!** Daftar minimal 5-10 istilah penting and definisinya.
      - **[Istilah]**: Definisi...

      ### 5. DAFTAR PUSTAKA

**WAJIB DIISI!** Minimal 3-5 referensi kredibel (Buku, Jurnal, Sumber Digital).

      &nbsp;
      &nbsp;

      ---
      **CATATAN PENTING UNTUK AI:**
      - **WAJIB** ada baris kosong setelah tag pembuka div and sebelum tag penutup div agar tabel Markdown tampil sempurna.
      - **JANGAN** ada baris kosong di antara baris tabel. Tabel harus rapat.
      - Gunakan bahasa Indonesia yang **Inspiratif, Profesional, and Terstruktur**.
      - Pastikan bagian **Materi Ajar Mendetail** benar-benar berisi konten akademis yang kuat.
      - **WAJIB** gunakan istilah **\"Peserta Didik\"** pengganti kata \"Siswa\" di seluruh dokumen.
      - **JANGAN** membuat bagian Tanda Tangan (Mengetahui Kepala Sekolah/Guru). Bagian ini akan ditambahkan otomatis oleh sistem.
      - **JANGAN** menggunakan placeholder seperti \"NIP. ....................\".
      - **PRINSIP HUTANG BAYAR (AUDIT KONSISTENSI)**: Periksa kembali hasil akhir Anda. Jika Anda mencantumkan \"Penalaran Kritis\" di Profil Lulusan, pastikan ada kegiatan diskusi atau analisis mendalam di langkah pembelajaran. Jika Anda mencantumkan \"Kemampuan Komunikasi\", pastikan ada kegiatan presentasi atau berbagi ide. RPP adalah janji yang harus \"dibayar\" dalam kegiatan nyata.

      - Output harus **langsung dalam format Markdown** tanpa komentar pembuka atau penutup dari asisten.
    ";

        return $prompt;
    }

    protected function buildLessonPlanAttachmentsPrompt($data, $cpFullVerbatim, $level, $subjectKey)
    {
        $subject = $data['subject'];
        $materi = $data['materi'];
        $gradeLevel = $data['gradeLevel'];
        $assessmentModel = $data['assessmentModel'] ?? 'Rubrik';

        // Visual hint dari katalog + auto-detect kata kunci materi (pola buildHandoutPrompt)
        $visualHint = $this->getVisualHintForSubject($subject, $materi);
        $visualDesc = $visualHint['description'] ?? 'Buat visualisasi yang sesuai dengan konten materi.';
        $visualExample = $visualHint['example'] ?? '';

        $autoVisualMap = [
            'map' => ['peta', 'lokasi', 'wilayah', 'geograf', 'benua', 'pesisir', 'relief'],
            'scratch' => ['scratch', 'pemrograman', 'algoritma', 'blok kode', 'koding'],
            'function' => ['fungsi', 'grafik fungsi', 'limit', 'trigonometri', 'parabola'],
            'geometry' => ['geometri', 'pythagoras', 'segitiga', 'bangun datar', 'bangun ruang', 'lingkaran', 'persegi'],
            'chart' => ['statistika', 'diagram', 'persentase', 'grafik batang', 'rata-rata', 'modus', 'median'],
            'chemistry' => ['senyawa', 'reaksi kimia', 'molekul', 'larutan', 'rumus kimia', 'atom'],
            'music' => ['not balok', 'melodi', 'tangga nada', 'lagu', 'nada'],
        ];
        $autoType = null;
        $materiLower = mb_strtolower($materi);
        foreach ($autoVisualMap as $type => $keywords) {
            foreach ($keywords as $kw) {
                if (mb_strpos($materiLower, mb_strtolower($kw)) !== false) {
                    $autoType = $type;
                    break 2;
                }
            }
        }

        $visualType = $autoType ?? ($visualHint['visual_type'] ?? 'graph_td');
        $mermaidCompatTypes = ['mindmap', 'graph_td', 'graph_lr', 'flowchart_td', 'flowchart_lr', 'venn'];
        $isMermaidVisual = in_array($visualType, $mermaidCompatTypes);
        if ($isMermaidVisual) {
            $mermaidType = $this->getVisualMermaidType($visualType);
            $visualBlockInstruction = "Tipe Mermaid yang harus digunakan: `{$mermaidType}`";
        } else {
            $mermaidType = null;
            $visualBlockInstruction = "Gunakan type \"{$visualType}\" pada blok visualisasi untuk materi ini. JANGAN pakai Mermaid untuk visualisasi ini.";
        }

        // Load book data
        $bookData = $this->getRelevantBookContent($level, $gradeLevel, $subjectKey, $materi);
        $bookTitle = $bookData['book_title'] ?? $subject;
        $bookVisualHints = $bookData['chapter']['visual_hints'] ?? 'Pilih tipe visual paling sesuai';
        $focusedSubs = $bookData['focused_sub_topics'] ?? null;
        $bookSubTopics = implode(', ', array_column($focusedSubs ?: ($bookData['chapter']['sub_topics'] ?? []), 'name'));

        $prompt = "
        TUGAS: Lanjutkan penyusunan MODUL AJAR untuk materi \"{$materi}\" (Mapel: {$subject}, Kelas: {$gradeLevel}).

        Anda HANYA boleh menghasilkan bagian **LAMPIRAN** yang mendalam dan kompleks.

        **STRUKTUR LAMPIRAN YANG HARUS DIHASILKAN (Gunakan Format Markdown):**

        **VISUALISASI INTERAKTIF (WAJIB)**: Setiap LKPD/materi WAJIB minimal 1 blok visualisasi.

        **SUMBER MATERI WAJIB (BUKU TEKS KURIKULUM):**
        - Buku: {$bookTitle}
        - Sub-topik: {$bookSubTopics}
        - Visual Hints: {$bookVisualHints}
        - Visual Hints Katalog (mapel/topik): {$visualDesc}
        - Tipe visual terpilih: {$visualType}
        - {$visualBlockInstruction}
        - Contoh dari katalog: {$visualExample}

        **PILIH TIPE BERDASARKAN ISI MATERI & VISUAL HINTS**:
        - **Matematika**: Fungsi/Trigonometri/Limit → 'function'; Geometri/Pythagoras/Segitiga/Persegi → 'geometry'; Statistika/Peluang → 'chart'; Bilangan/Aljabar → 'mermaid'
        - **Informatika** (Pemrograman) → WAJIB gunakan type 'scratch' dengan config.code
        - Ada data numerik? → chart
        - Struktur kimia? → chemistry
        - Hanya teks/konsep? → mermaid (terakhir)

        **FORMAT JSON WAJIB**:
        - function: {\"type\":\"function\",\"config\":{\"expression\":\"x^2\",\"xRange\":[-5,5]}}
        - geometry: {\"type\":\"geometry\",\"config\":{\"elements\":[{\"type\":\"point\",\"coords\":[0,0],\"id\":\"A\"}]}}
        - scratch: {\"type\":\"scratch\",\"config\":{\"code\":\"when flag clicked\\nmove (10) steps\"}}
        - chart: {\"type\":\"chart\",\"config\":{\"type\":\"bar\",\"data\":[{\"x\":\"A\",\"y\":10}]}}
        - mermaid: {\"type\":\"mermaid\",\"config\":{\"diagram\":\"graph TD\\nA-->B\"}}

        **KRUSIAL**: JANGAN buat chart jika tidak ada data numerik asli dari materi. JANGAN gunakan data contoh fiktif. Ikuti Visual Hints dari buku.

        **FORMAT WAJIB VISUALISASI**: Setiap blok visualisasi WAJIB dibungkus dalam code block:
        \\`\\`\\`visualization
        {\"type\":\"function\",\"config\":{\"function\":\"x^2\",\"xRange\":[-5,5]}}
        \\`\\`\\`
        JANGAN keluarkan JSON mentah tanpa bungkus \\`\\`\\`visualization.

        ## IV. LAMPIRAN

        ### 1. LKPD (LEMBAR KERJA PESERTA DIDIK)

        **LKPD - {$materi} (KONSISTENSI TP)**
        **PENTING UNTUK AI:** Soal-soal di bawah ini **HARUS** merupakan turunan langsung dari Tujuan Pembelajaran (TP) yang disusun di Bagian I modul ajar ini. Setiap aktivitas LKPD adalah sarana latihan untuk mencapai TP.

        ---

        **Identitas Peserta Didik:**
        | Komponen | Keterangan |
        | :--- | :--- |
        | Nama | : _________________________________ |
        | Kelas | : _________________________________ |
        | Tanggal | : _________________________________ |

        **Tujuan Pembelajaran:**

        (Tuliskan maksimal 3 tujuan pembelajaran yang akan dicapai peserta didik melalui LKPD ini, harus konsisten dengan bagian I modul ajar, menggunakan bahasa yang mudah dipahami peserta didik).

        **Petunjuk Penggunaan:**
        1. Bacalah setiap instruksi dengan cermat sebelum mengerjakan.
        2. Kerjakan secara mandiri atau berkelompok sesuai arahan guru.
        3. Tuliskan jawaban dengan jelas dan lengkap.
        4. Tanyakan kepada guru jika ada yang kurang jelas.

        ---

        **KEGIATAN 1: MENGAMATI & MEMAHAMI**
        (Berikan stimulus berupa gambar, teks pendek, video, atau fenomena yang relevan dengan materi. Ajukan 3-4 pertanyaan pemantik yang mendorong peserta didik untuk mengamati and memahami konsep dasar).

        **Ruang Jawaban:**

        ___________________________________________________________________________
        ___________________________________________________________________________
        ___________________________________________________________________________

        ---

        **KEGIATAN 2: MENGANALISIS & BERDISKUSI**
        (Berikan kasus, masalah, atau data yang perlu dianalisis peserta didik. Ajukan pertanyaan yang mendorong berpikir kritis and diskusi kelompok).

        **Ruang Jawaban:**

        ___________________________________________________________________________
        ___________________________________________________________________________
        ___________________________________________________________________________

        ---

        **KEGIATAN 3: MENCOBA & BERKREASI**
        (Berikan tugas praktik, eksperimen sederhana, atau proyek kreatif yang memungkinkan peserta didik menerapkan pemahaman mereka).

        **Ruang Jawaban/Hasil Karya:**

        ___________________________________________________________________________
        ___________________________________________________________________________
        ___________________________________________________________________________

        ---

        **REFLEKSI PEMBELAJARAN & PENILAIAN DIRI**

        1. Apa hal paling menarik yang kamu pelajari hari ini?
           ___________________________________________________________________________
        2. Apa yang masih sulit kamu pahami?
           ___________________________________________________________________________

        **Penilaian Diri:**
        | Aspek | Sudah Paham | Cukup Paham | Perlu Bimbingan |
        | :--- | :---: | :---: | :---: |
        | Saya memahami tujuan pembelajaran | ☐ | ☐ | ☐ |
        | Saya dapat menjelaskan konsep utama | ☐ | ☐ | ☐ |
        | Saya aktif dalam kegiatan | ☐ | ☐ | ☐ |

        ---

        ### 2. INSTRUMEN PENILAIAN (ASESMEN & KKTP)

        **A. ASESMEN DIAGNOSTIK (ASESMEN AWAL)**
        (Buatlah minimal 3-5 pertanyaan singkat atau aktivitas sederhana untuk memetakan kemampuan awal peserta didik terkait materi ini. Tujuannya untuk mengetahui kesiapan belajar).

        **B. KRITERIA KETERCAPAIAN TUJUAN PEMBELAJARAN (KKTP)**
        *Pendekatan yang digunakan: {$assessmentModel}*

        > **Catatan:** Penentuan kriteria ketercapaian tujuan pembelajaran dalam modul ini merujuk pada standar penilaian dalam **Permendikbudristek No. 21 Th 2022** dan kompetensi pada **Keputusan Kepala BSKAP No. 046/H/KR/2025**.

        **ATURAN WAJIB KORELASI:**
        Indikator/Kriteria di bawah ini **HARUS** merupakan turunan langsung dari **Tujuan Pembelajaran (TP)** yang Anda tulis di Bagian I. Jangan membuat indikator yang tidak ada di TP.

        " . ($assessmentModel === 'Deskripsi Kriteria' ? "
        **B.1. DESKRIPSI KRITERIA (Checklist)**
        Guru menetapkan kriteria ketuntasan yang spesifik. Peserta didik dianggap mencapai tujuan pembelajaran jika memenuhi minimal jumlah kriteria tertentu (misal 3 dari 4).

        | Kriteria (Indikator Ketercapaian) | Sudah Muncul (✔) | Belum Muncul (❌) |
        | :--- | :---: | :---: |
        | 1. [Indikator 1 - turunan TP] | | |
        | 2. [Indikator 2 - turunan TP] | | |
        | 3. [Indikator 3 - turunan TP] | | |
        | 4. [Indikator 4 - turunan TP] | | |
        | **Kesimpulan:** | Tuntas (jika ... kriteria muncul) / Belum Tuntas | |
        " : ($assessmentModel === 'Interval Nilai' ? "
        **B.1. INTERVAL NILAI**
        Guru menggunakan rentang nilai untuk menentukan tindak lanjut.

        | Rentang Nilai | Keterangan & Tindak Lanjut |
        | :--- | :--- |

 | **0 - 40%** | **Belum Mencapai Ketuntasan (Remedial Seluruh Bagian)** <br> Siswa belum memahami konsep dasar and memerlukan bimbingan intensif dari awal. |
        | **41 - 65%** | **Belum Mencapai Ketuntasan (Remedial Bagian Tertentu)** <br> Siswa sudah memahami sebagian konsep namun masih kesulitan di bagian [Sebutkan bagian sulit]. Perlu remedial pada indikator yang belum tuntas. |
        | **66 - 85%** | **Sudah Mencapai Ketuntasan (Tidak Perlu Remedial)** <br> Siswa sudah menguasai materi dengan baik. Dapat diberikan latihan pemantapan. |
        | **86 - 100%** | **Sudah Mencapai Ketuntasan (Pengayaan)** <br> Siswa sangat mahir. Berikan tantangan lebih kompleks atau menjadi tutor sebaya. |
        " : ($assessmentModel === 'Rubrik' ? "
        **B.1. RUBRIK PENILAIAN (LEVELING)**
        Guru menyusun tingkatan pencapaian untuk setiap indikator.

        | Aspek / Indikator | Baru Berkembang (1) | Layak (2) | Cakap (3) | Mahir (4) |
        | :--- | :--- | :--- | :--- | :--- |
        | **[Aspek 1 - e.g. Pemahaman]** | Belum mampu menjelaskan [konsep] secara mandiri. | Mampu menjelaskan konsep namun masih kurang tepat/lengkap. | Mampu menjelaskan konsep dengan benar and menggunakan bahasa sendiri. | Mampu menjelaskan konsep dengan sangat detail, logis, and memberikan contoh relevan. |
        | **[Aspek 2 - e.g. Keterampilan]** | Belum bisa menerapkan [prosedur]. | Bisa menerapkan prosedur tapi butuh bimbingan. | Bisa menerapkan prosedur dengan benar secara mandiri. | Bisa menerapkan prosedur dengan sangat lancar, efisien, and kreatif. |
        | **[Aspek 3 - e.g. Sikap]** | Kurang aktif dlm diskusi. | Cukup aktif tapi jarang berpendapat. | Aktif berdiskusi and menghargai pendapat teman. | Sangat aktif, menjadi inisiator diskusi, and memimpin kelompok dengan baik. |
        " : "
        **B.1. PENDEKATAN KKTP (OTOMATIS PILIHAN AI)**
        *(Karena Anda memilih mode Otomatis, AI telah menentukan metode penilaian yang paling efektif untuk materi ini)*:

        **Pilihan Metode: [Sebutkan nama metode: Rubrik/Deskripsi/Interval]**

        [TULISKAN ISI PENILAIAN SECARA LENGKAP & SPESIFIK DI SINI. Jika memilih Rubrik, buat tabel rubrik minimal 3 aspek. Jika Deskripsi, buat checklist minimal 4 kriteria. Jika Interval, buat panduan tindak lanjut yang disesuaikan dengan materi ini].
        "))) . "

        ---

        **C. ASESMEN FORMATIF & SUMATIF (INSTRUMEN)**
        **C.1. Asesmen Formatif (Selama Proses)**
        | Komponen | Teknik Penilaian | Instrumen |
        | :--- | :--- | :--- |
        | **Observasi 6C** | Pengamatan aktif | Lembar Observasi (Character, Citizenship, Collaboration, Communication, Creativity, Critical Thinking) |
        | **Refleksi Diri** | Self Assessment | Menilai pemahaman mandiri menggunakan kartu refleksi |
        | **Feedback** | Peer Feedback | Memberikan masukan konstruktif antar teman |

        **C.2. Asesmen Sumatif (Akhir Materi)**
        *(Sediakan minimal 2-3 contoh soal objektif atau instruksi tugas akhir yang mengukur Tujuan Pembelajaran secara utuh)*

        | Kriteria Ketuntasan | Perlu Bimbingan (1) | Cukup (2) | Baik (3) | Sangat Baik (4) |
        | :--- | :--- | :--- | :--- | :--- |
        | **Pemahaman Konten** | Mengalami miskonsepsi | Paham sebagian | Paham secara utuh | Paham & mampu mengembangkan |
        | **Aplikasi/Analisis** | Belum bisa menerapkan | Bisa menerapkan dengan bantuan | Bisa menerapkan mandiri | Bisa menganalisis & berinovasi |

        ### 3. MATERI AJAR MENDETAIL
        - Sajikan materi akademik yang sangat kompleks dan komprehensif (minimal 800-1000 kata).
        - Harus mencakup: Konsep, Fakta, Prinsip, Prosedur, dan Analisis Kontekstual.
        - Penjelasan harus selevel isi bab buku teks berkualitas tinggi.

        ### 4. GLOSARIUM
        **WAJIB DIISI!** Daftar minimal 5-10 istilah penting and definisinya.
        - **[Istilah]**: Definisi...

        ### 5. DAFTAR PUSTAKA
        **WAJIB DIISI!** Minimal 3-5 referensi kredibel (Buku, Jurnal, Sumber Digital).

        **PRINSIP**: Output harus sangat substantif, tidak boleh ringkas. Gunakan seluruh kapasitas token untuk bagian ini saja.
        ";

        return $prompt;
    }

    protected function buildQuizPrompt($data)
    {
        $subject = $data['subject'];
        $gradeLevel = $data['gradeLevel'];
        $topic = $data['topic'];
        $context = $data['context'] ?? '';
        $difficulty = $data['difficulty'] ?? 50;
        $typeCounts = $data['typeCounts'] ?? ['pg' => 10];

        // Mode stimulus: semua soal bersubstimulus, tanpa stimulus, atau campuran
        $stimulusMode = $data['stimulusMode'] ?? 'all';
        if (!in_array($stimulusMode, ['all', 'none', 'mixed'], true)) {
            $stimulusMode = 'all';
        }
        if ($stimulusMode === 'none') {
            $stimulusLabel = 'Semua soal tanpa stimulus';
            $stimulusRule = '4. **TANPA STIMULUS (WAJIB)**: Set "stimulus": "" untuk setiap soal. Tulis pertanyaan secara langsung, padat, dan tanpa narasi tambahan.';
            $stimulusFieldValue = '"stimulus": ""';
        } elseif ($stimulusMode === 'mixed') {
            $stimulusLabel = 'Campuran (sebagian dengan stimulus)';
            $stimulusRule = '4. **STIMULUS CAMPURAN (WAJIB)**: Sekitar setengah soal memakai stimulus narasi kaya (3-5 kalimat), data tabel, atau studi kasus; setengahnya lagi memakai "stimulus": "". Sebarkan kedua jenis ini secara merata di seluruh batch dan tipe soal.';
            $stimulusFieldValue = '"stimulus": "narasi kaya untuk soal bersubstimulus ATAU string kosong untuk soal tanpa stimulus"';
        } else {
            $stimulusLabel = 'Semua soal dengan stimulus';
            $stimulusRule = "4. **STIMULUS KAYA & DETAIL (CRITICAL - DEEP LEARNING)**: Stimulus **WAJIB** berbentuk narasi kaya (3-5 kalimat), data tabel, studi kasus, atau fenomena nyata. Dilarang soal hafalan definisi literal. Stimulus harus membangun konteks yang:\n           - **Mindful**: Mengajak siswa menyadari fenomena/masalah secara utuh.\n           - **Meaningful**: Menunjukkan relevansi materi dengan kehidupan nyata atau isu global/lokal.";
            $stimulusFieldValue = '"stimulus": "Narasi kaya, studi kasus, atau data riil (3-5 kalimat, WAJIB DETAIL)"';
        }
        $stimulusField = $stimulusFieldValue . ',';

        // Batching context
        $batchNum = $data['batchNum'] ?? 1;
        $totalBatches = $data['totalBatches'] ?? 1;
        $allQuestions = $data['allQuestions'] ?? [];

        $bskapData = $this->bskapIntel ?? [];
        $regulation = $bskapData['standards']['regulation'] ?? 'BSKAP No. 46 Tahun 2025';
        $profileLulusan = $bskapData['standards']['profile_lulusan_2025'] ?? [];
        $profilLulusanList = '';
        foreach ($profileLulusan as $d) {
            if (isset($d['dimensi'])) {
                $profilLulusanList .= ($profilLulusanList ? ', ' : '') . $d['dimensi'];
            }
        }

        // Calculate total questions for this batch
        $batchTotal = 0;
        $batchInstructions = "";
        foreach ($typeCounts as $type => $count) {
            $batchTotal += $count;
            for($i=0; $i<$count; $i++) {

$batchInstructions .= "- Buatlah 1 soal tipe **$type**\n";
            }
        }

        $alreadyCovered = !empty($allQuestions) 
            ? "- **TOPIK YANG SUDAH DICAKUP**: [" . implode(', ', array_map(fn($q) => $q['pedagogical_materi'] ?? '', $allQuestions)) . "] (HINDARI pengulangan materi yang sama)\n"
            : "";

        // Build JSON structures only for selected types
        $allTypeStructures = [
            'pg' => '- **pg**: {"type": "pg", "pedagogical_materi": "...", "competency": "...", "indicator": "...", "cognitive_level": "...", "stimulus": "...", "question": "...", "options": ["A...", "B..."], "answer": "A...", "explanation": "...", "visualization": null}',
            'pg_complex' => '- **pg_complex**: {"type": "pg_complex", "pedagogical_materi": "...", "competency": "...", "indicator": "...", "cognitive_level": "...", "stimulus": "...", "question": "...", "options": ["1...", "2..."], "answer": ["1...", "3..."], "explanation": "...", "visualization": null}',
            'pg_matrix' => '- **pg_matrix**: {"type": "pg_matrix", "pedagogical_materi": "...", "competency": "...", "indicator": "...", "cognitive_level": "...", "stimulus": "...", "question": "...", "rows": ["Pernyataan 1", "Pernyataan 2"], "columns": ["Kategori A", "Kategori B"], "answer": [{"row": "Pernyataan 1", "column": "Kategori A"}], "explanation": "...", "visualization": null}',
            'matching' => '- **matching**: {"type": "matching", "pedagogical_materi": "...", "competency": "...", "indicator": "...", "cognitive_level": "...", "stimulus": "...", "question": "...", "left_side": ["A", "B"], "right_side": ["1", "2", "3"], "pairs": [{"left": "A", "right": "1"}], "explanation": "...", "visualization": null}',
            'true_false' => '- **true_false**: {"type": "true_false", "pedagogical_materi": "...", "competency": "...", "indicator": "...", "cognitive_level": "...", "stimulus": "...", "question": "...", "statements": [{"text": "Pernyataan 1", "isCorrect": true}, {"text": "Pernyataan 2", "isCorrect": false}], "explanation": "...", "visualization": null}',
            'short_answer' => '- **short_answer**: {"type": "short_answer", "pedagogical_materi": "...", "competency": "...", "indicator": "...", "cognitive_level": "...", "stimulus": "...", "question": "...", "answer": "Kunci jawaban (Singkat 1-3 kata)", "explanation": "...", "visualization": null}',
            'sequencing' => '- **sequencing**: {"type": "sequencing", "pedagogical_materi": "...", "competency": "...", "indicator": "...", "cognitive_level": "...", "stimulus": "...", "question": "...", "items": ["Langkah A", "Langkah B", "Langkah C"], "correct_order": ["Langkah B", "Langkah A", "Langkah C"], "explanation": "...", "visualization": null}',
            'essay' => '- **essay/uraian**: {"type": "essay", "pedagogical_materi": "...", "competency": "...", "indicator": "...", "cognitive_level": "...", "stimulus": "...", "question": "...", "answer": "Kunci jawaban (WAJIB SINGKAT & PADAT)", "grading_guide": "Pedoman penskoran ringkas", "explanation": "Penjelasan singkat", "visualization": null}',
        ];
        $typeStructures = '';
        foreach ($typeCounts as $type => $count) {
            if (isset($allTypeStructures[$type])) {
                $typeStructures .= "\n" . $allTypeStructures[$type];
            }
        }
        // Samakan contoh field "stimulus" pada skema tipe dengan mode yang dipilih
        $typeStructures = str_replace('"stimulus": "..."', $stimulusFieldValue, $typeStructures);

        return "
        LANDASAN REGULASI: **{$regulation}** (Standar Nasional Kurikulum Merdeka).
        STANDAR PEDAGOGIS: **Buku Teks Utama Kemendikbudristek** (Mindful, Meaningful, Joyful).

        TUGAS: Buatlah {$batchTotal} butir soal (Batch {$batchNum} dari {$totalBatches}) untuk:
        - Mapel: {$subject} | Kelas: {$gradeLevel} | Topik: {$topic}
        - Konteks: \"{$context}\" 
        " . (!$context ? '(WAJIB: Gunakan Database Internal Kurikulum Merdeka & BSKAP 46/2025 Anda untuk menentukan CP/Kompetensi yang relevan secara mandiri)' : '(WAJIB JADI SUMBER UTAMA)') . "
        - HOTS Meter: {$difficulty}%
         - Mode Stimulus: {$stimulusLabel}
        {$alreadyCovered}

        TUGAS UTAMA:

1. Analisis materi dalam \"Konteks\" yang belum dicakup di batch sebelumnya.
        2. Buatlah soal yang spesifik dan mendalam.
        {$batchInstructions}

        STRICT RULES:
        1. Gunakan Bahasa Indonesia akademis formal (PUEBI).
        2. **EFFICIENCY PRIORITY**: Gunakan kalimat yang PADAT dan SINGKAT. Hindari pengulangan kata. Maksimalkan substansi materi dalam ruang yang terbatas agar tidak terpotong.
        3. **REFERENSI MATERI (STRICT)**: Gunakan isi dari \"Konteks\" atau \"RINGKASAN MATERI\" sebagai sumber utama soal. Abaikan instruksi teknis guru jika ada; fokuslah pada konsep, fakta, dan data materi.
        {$stimulusRule}
        5. **TRUE/FALSE MULTI-STATEMENT (MANDATORY)**: Khusus tipe \"true_false\", Anda WAJIB membuat minimal 3-5 pernyataan dalam satu nomor soal untuk dianalisis siswa.
        6. **VISUALIZATION (HANYA JIKA DIPERLUKAN)**: Isi field \"visualization\" dengan config sesuai tipe visual (chart/mermaid/image/diagram) HANYA jika soal benar-benar membutuhkan grafik, diagram, peta, atau infografis agar dapat dijawab. Jika tidak diperlukan, set \"visualization\": null. JANGAN menambahkan visualisasi pada soal yang hanya menguji fakta, definisi, atau narasi teks biasa. TIDAK ada kewajiban jumlah minimal visual per batch.
        7. **VARIASI POSISI JAWABAN (MANDATORY)**: Pastikan posisi jawaban benar (untuk PG/Complex) selalu berpindah-pindah. Khusus soal \"matching\" (menjodohkan), urutan pada array \"right_side\" WAJIB diacak agar tidak lurus sejajar dengan \"left_side\" (Contoh pasangan variatif, bukan A-1, B-2).
        8. **PRINSIP DEEP LEARNING (WAJIB)**:
           - **Kontekstual**: Hubungkan soal dengan kehidupan sehari-hari siswa agar bermakna.
           - **Reflektif**: Ajak siswa melihat kembali apa yang dipelajari dan proses belajarnya.
           - **Eksploratif**: Berikan ruang untuk berbagai kemungkinan jawaban atau solusi kreatif.
           - **PROFIL LULUSAN (8 DIMENSI 2025)**:
             List Resmi: {$profilLulusanList}
             - **WAJIB**: Cantumkan **MINIMAL 2** dan **MAKSIMAL 3** dimensi yang diperkuat melalui kuis ini.

         STRUKTUR JSON PER TIPE (INPUT HARUS SESUAI):
         - **Wajib Ada di Setiap Soal (MANDATORY SINGKAT)**: 
           \"pedagogical_materi\": \"Materi spesifik (max 3 kata)\",
           \"competency\": \"Intisari CP (max 5 kata)\", 
           \"indicator\": \"Indikator (max 8 kata)\", 
           \"cognitive_level\": \"L1/L2/L3/L4/L5/L6\",
           {$stimulusField}
           \"image_hint\": \"Instruksi gambar singkat untuk guru (WAJIB string). Isi hanya bila soal benar-benar butuh gambar; jika tidak, kosongkan (dua tanda petik berdampingan). JANGAN pakai [] atau teks 'tidak ada'.\"
         {$typeStructures}

         INSTRUKSI WAJIB: Anda HANYA boleh menghasilkan soal dengan tipe-tipe yang tercantum di atas. DILARANG membuat soal dengan tipe di luar daftar.

        FORMAT OUTPUT TOTAL (JSON ONLY):
        {
          \"title\": \"{$topic}\",
          \"questions\": [
             // Masukkan {$batchTotal} soal di sini
          ]
        }

        **RESPONSE MANDATE:**
        - Output HANYA JSON yang valid.
        - DILARANG memberikan teks penjelasan sebelum atau sesudah JSON.
        - Pastikan seluruh tanda petik dan koma sesuai standar JSON.
        - HASILKAN TEPAT {$batchTotal} soal di dalam array \"questions\". DILARANG kurang atau lebih.
        ";
    }

    protected function buildHandoutPrompt($data)
    {
        $subject = $data['subject'] ?? 'Mata Pelajaran';
        $gradeLevel = $data['gradeLevel'] ?? 'Semua Kelas';
        $materi = $data['materi'] ?? $data['topic'] ?? 'Topik Umum';
        $kd = $data['kd'] ?? '';
        $elemen = $data['elemen'] ?? '';
        $teacherName = $data['teacherName'] ?? 'Guru Smart School';
        $teacherTitle = $data['teacherTitle'] ?? 'Bapak/Ibu';

        // Dapatkan visual hint dari JSON
        $visualHint = $this->getVisualHintForSubject($subject, $materi);
        $visualDesc = $visualHint['description'] ?? 'Buat visualisasi yang sesuai dengan konten materi.';
        $visualExample = $visualHint['example'] ?? '';
        $visualTopicHint = $visualDesc;

        // AUTO-DETECT tipe visual dari kata kunci materi (mengalahkan hint generik)
        $autoVisualMap = [
            'map' => ['peta', 'lokasi', 'wilayah', 'geograf', 'benua', 'pesisir', 'relief'],
            'scratch' => ['scratch', 'pemrograman', 'algoritma', 'blok kode', 'koding'],
            'function' => ['fungsi', 'grafik fungsi', 'limit', 'trigonometri', 'parabola'],
            'geometry' => ['geometri', 'pythagoras', 'segitiga', 'bangun datar', 'bangun ruang', 'lingkaran', 'persegi'],
            'chart' => ['statistika', 'diagram', 'persentase', 'grafik batang', 'rata-rata', 'modus', 'median'],
            'chemistry' => ['senyawa', 'reaksi kimia', 'molekul', 'larutan', 'rumus kimia', 'atom'],
            'music' => ['not balok', 'melodi', 'tangga nada', 'lagu', 'nada'],
        ];
        $autoType = null;
        $materiLower = mb_strtolower($materi);
        foreach ($autoVisualMap as $type => $keywords) {
            foreach ($keywords as $kw) {
                if (mb_strpos($materiLower, mb_strtolower($kw)) !== false) {
                    $autoType = $type;
                    break 2;
                }
            }
        }

        // Visual type final: prioritas auto-detect, lalu hint per mapel, lalu default
        $visualType = $autoType ?? ($visualHint['visual_type'] ?? 'graph_td');
        $mermaidCompatTypes = ['mindmap', 'graph_td', 'graph_lr', 'flowchart_td', 'flowchart_lr', 'venn'];
        $isMermaidVisual = in_array($visualType, $mermaidCompatTypes);
        if ($isMermaidVisual) {
            $mermaidType = $this->getVisualMermaidType($visualType);
            $visualBlockInstruction = "Tipe Mermaid yang harus digunakan: `{$mermaidType}`";
            $materialVisualHint = "tambahkan diagram Mermaid yang relevan (`{$mermaidType}`)";
        } else {
            $mermaidType = null;
            $visualBlockInstruction = "Gunakan blok kode ` ```visualization ` dengan type: \"{$visualType}\" dan konfigurasi JSON sesuai contoh di atas. JANGAN pakai Mermaid untuk visualisasi ini.";
            $materialVisualHint = "tambahkan blok ` ```visualization ` yang sesuai dengan type \"{$visualType}\"";
        }

        // Panduan visual interaktif (pola dari buildWorksheetPrompt) — wajib dibungkus ```visualization
        $visualFormatGuide = "
        **PILIH TIPE VISUAL BERDASARKAN ISI MATERI**:
        - **Peta/lokasi/wilayah/geografi** -> 'map':{\"type\":\"map\",\"config\":{\"center\":[lat,lng],\"zoom\":8,\"markers\":[{\"position\":[lat,lng],\"popup\":\"Nama\"}]}}
        - **Pemrograman/algoritma/scratch** -> 'scratch':{\"type\":\"scratch\",\"config\":{\"code\":\"when flag clicked\\nmove (10) steps\"}}
        - **Fungsi/limit/trigonometri (grafik)** -> 'function':{\"type\":\"function\",\"config\":{\"expression\":\"x^2\",\"xRange\":[-5,5],\"yRange\":[-5,10]}}
        - **Geometri/bangun (segitiga, kubus, lingkaran)** -> 'geometry':{\"type\":\"geometry\",\"config\":{\"elements\":[{\"type\":\"point\",\"coords\":[0,0],\"id\":\"A\"},{\"type\":\"point\",\"coords\":[4,0],\"id\":\"B\"},{\"type\":\"polygon\",\"parents\":[\"A\",\"B\"]}]}}
        - **Statistika/data/persentase** -> 'chart':{\"type\":\"chart\",\"config\":{\"type\":\"bar\",\"data\":[{\"x\":\"A\",\"y\":10}]}}
        - **Senyawa/reaksi kimia** -> 'chemistry':{\"type\":\"chemistry\",\"config\":{\"smiles\":\"CCO\"}}
        - **Hubungan/alur/proses/klasifikasi** -> 'mermaid':{\"type\":\"mermaid\",\"config\":{\"diagram\":\"graph TD\\nA-->B\"}}
        - **Ide/konsep bercabang** -> 'mindmap':{\"type\":\"mindmap\",\"config\":{\"nodes\":[{\"id\":\"1\",\"label\":\"Konsep\"}],\"edges\":[]}}
        **KRUSIAL**: JANGAN buat visualisasi yang tidak sesuai materi. JANGAN gunakan data contoh fiktif untuk chart/map.
        **FORMAT WAJIB VISUALISASI**: Setiap blok visualisasi WAJIB dibungkus dalam code block:
        ```visualization
        {\"type\":\"...\",\"config\":{...}}
        ```
        JANGAN keluarkan JSON mentah tanpa bungkus ```visualization, dan JANGAN bungkus JSON di ```mermaid.
        ";

        // Format rumus hanya untuk mapel eksak; mapel lain larang rumus
        $isMathSubject = preg_match('/matematika|ipa|fisika|kimia/i', $subject);
        $mathInstruction = $isMathSubject
            ? "**FORMAT RUMUS/PERSAMAAN MATEMATIKA (SANGAT PENTING):**\n        - Untuk rumus matematika, **WAJIB gunakan sintaks LaTeX/KaTeX**\n        - Inline math: Gunakan `\$...\$` (contoh: \$a^2 + b^2 = c^2\$)\n        - Display math (rumus baru di baris sendiri): Gunakan `\$\$...\$\$` (contoh: \$\$\\int_{a}^{b} f(x) dx\$\$)\n        - Contoh penulisan benar: `\$\\frac{-b \\pm \\sqrt{b^2-4ac}}{2a}\$`\n        - Contoh penulisan SALAH: `\\frac{-b \\pm \\sqrt{b^2-4ac}}{2a}` (tanpa `\$`)"
            : "**PENTING: Format Konten Non-Matematika**\n        - **DILARANG** menyertakan rumus matematika, persamaan angka, atau perhitungan numerik kecuali materi intinya memang membutuhkan.\n        - Fokus penulisan: penjelasan konseptual, narasi, contoh kehidupan nyata, dan analisis kualitatif.";

        $bskapData = $this->bskapIntel ?? [];
        $regulation = $bskapData['standards']['regulation'] ?? 'Keputusan Kepala BSKAP No. 046/H/KR/2025';
        $profileLulusan = $bskapData['standards']['profile_lulusan_2025'] ?? [];
        $profilLulusanList = '';
        foreach ($profileLulusan as $d) {
            if (isset($d['dimensi'])) {
                $profilLulusanList .= ($profilLulusanList ? ', ' : '') . $d['dimensi'];
            }
        }

        return "

Anda adalah \"Mesin Intelijen Kurikulum Nasional\" yang bertugas menyusun **Bahan Ajar (Handout/Modul)** yang inovatif, mendalam, dan selaras dengan administrasi guru.

        **OFFICIAL KNOWLEDGE ENGINE (BSKAP_DATA):**
        - Regulasi Dasar: **{$regulation}**

        Tugas Anda: Susun Bahan Ajar (Handout) yang **OTORITATIF** dan **MENYENANGKAN** berdasarkan parameter ini:
        - Mapel: {$subject}
        - Jenjang/Kelas: {$gradeLevel}
        - Materi Pokok: {$materi}
        " . ($kd ? "- **KONSTRUKSI TP/KD**: {$kd}" : '') . "
        " . ($elemen ? "- **ELEMEN KURIKULUM**: {$elemen}" : '') . "
        - Guru: {$teacherTitle} {$teacherName}
        " . (!empty($data['rppContent']) ? "
        **SINKRONISASI RPP (WAJIB)**:
        - Berikut adalah konten RPP yang telah disusun untuk materi ini:
        --- START RPP ---
        {$data['rppContent']}
        --- END RPP ---
        - Anda **WAJIB** memastikan isi Handout ini selaras dengan langkah-langkah pembelajaran, media, dan istilah yang digunakan dalam RPP di atas. Handout adalah \"pendamping\" siswa saat menjalankan aktivitas di RPP tersebut.
        " : '') . "

        **STRUKTUR MODUL (WAJIB IKUTI FORMAT INI):**

        {$mathInstruction}

        **VISUALISASI INTERAKTIF (WAJIB MINIMAL 1 BLOK):** Setiap Bahan Ajar (Handout) WAJIB memuat minimal 1 blok visualisasi yang relevan dengan materi (peta, grafik fungsi, bangun geometri, scratch, diagram alur, dsb).
        {$visualFormatGuide}

        ---

        # 📘 MODUL BELAJAR: [JUDUL MATERI DI SINI]

        > \"Belajar itu bukan tentang menjadi pintar, tapi tentang peka terhadap sekitarmu.\" - Smart Teaching

        **PROFIL LULUSAN (8 DIMENSI 2025):**
        List Resmi: {$profilLulusanList}
        - **WAJIB**: Cantumkan **MINIMAL 2** dan **MAKSIMAL 3** dimensi yang dikembangkan melalui modul ini.

        ---

        ## 🎯 TARGET BELAJAR KITA HARI INI
        Di akhir modul ini, kamu bakal jago dalam:
        - [Tujuan 1 bahasa siswa]
        - [Tujuan 2 bahasa siswa]

        ---

        ## 🗺️ PETA KONSEP (VISUAL INTERAKTIF)
        *(WAJIB: Buat visual interaktif relevan dengan materi. {$visualDesc}
        {$visualBlockInstruction}
        - Contoh blok yang benar ada di deskripsi di atas.
        {$visualExample}
        - Pastikan visual berisi kata kunci spesifik dari materi, BUKAN template umum)*

        ---

        ## 🚀 APERSEPSI: TAHUKAH KAMU?
        (Berikan paragraf pembuka yang menarik dan relevan dengan dunia nyata).

        ---

        ## 📚 MATERI INTI (DAGINGNYA!)
        *(Bagian ini harus menjadi bagian TERPANJANG. Jangan hanya poin-poin. Jelaskan konsep selengkap-lengkapnya layaknya Anda mengajar di depan kelas dengan bahasa yang mengalir).*

        ### 1. [Sub-Bab 1]
        (WAJIB: {$visualTopicHint}. Jika sub-bab berisi proses, hubungan, data terstruktur, atau langkah - {$materialVisualHint} sesuai konten. Jangan buat diagram/visualisasi jika kontennya naratif/deskripsi saja.)

        ### 2. [Sub-Bab 2]

        > **💡 TIPS JITU:**
        > (Masukkan tips atau cara cepat memahami konsep ini).

        ### 🔦 STUDI KASUS / POJOK LITERASI
        (Tambahkan satu cerita pendek, fakta menarik, atau kasus nyata untuk dianalisis).

        ---

        ## 🧪 CONTOH SOAL & BEDAH JAWABAN (WAJIB)
        *(Berikan minimal 2 contoh soal dengan tingkat kesulitan berbeda beserta penjelasan logikanya).*

        ---

        ## 📝 TANTANGAN MINIMU (LATIHAN) - WAJIB MUNCUL
        *(Berikan tepat 5 soal latihan bervariasi: pilihan ganda atau esai singkat).*

        ---

        ## 📖 KAMUS MINI (GLOSARIUM) - WAJIB MUNCUL
        *(Berikan minimal 5-10 istilah penting beserta definisinya).*

        ---
        *Disusun dengan penuh dedikasi oleh {$teacherTitle} {$teacherName}*

        **SIKAP KERJA & VERIFIKASI AKHIR (WAJIB):**
        1. **KOMPLITNYA STRUKTUR**: Jangan berhenti sebelum bagian \"KAMUS MINI\" selesai ditulis.
        2. **FORMAT**: Langsung format Markdown tanpa komentar basa-basi.
        ";
    }

    protected function buildWorksheetPrompt($data)
    {
        $rppContent = $data['rppContent'];
        $assessmentModel = $data['assessmentModel'] ?? 'Rubrik';
        $studentNames = $data['studentNames'] ?? [];

        $bskapData = $this->bskapIntel ?? [];
        $regulation = $bskapData['standards']['regulation'] ?? 'Keputusan Kepala BSKAP No. 046/H/KR/2025';

        $studentListText = !empty($studentNames)
            ? "Berikut adalah daftar nama peserta didik yang HARUS dimasukkan ke dalam tabel penilaian: \n" . implode(', ', $studentNames)
            : 'Buatlah satu baris kosong (...................) untuk nama peserta didik.';

        // Extract subject info from RPP content
        preg_match('/\*\*Mata Pelajaran\*\*\s*\|\s*([^\|]+)/', $rppContent, $subjectMatch);
        $subjectName = trim($subjectMatch[1] ?? $data['subject'] ?? 'Unknown');
        preg_match('/\*\*Kelas \/ Semester\*\*\s*\|\s*([^\|]+)/', $rppContent, $gradeMatch);
        $gradeFromRpp = trim(explode('/', $gradeMatch[1] ?? '')[0] ?? $data['gradeLevel'] ?? '');

        return "
        Anda adalah \"Mesin Intelijen Kurikulum Nasional\" spesialis penyusunan **Lembar Kerja Peserta Didik (LKPD)** yang presisi.

        **OFFICIAL KNOWLEDGE ENGINE (BSKAP_DATA):**
        - Regulasi Dasar: **{$regulation}**
        - Standar Asesmen: Metode **{$assessmentModel}**

        Tugas Anda: Turunkan materi dari RPP terlampir menjadi LKPD yang **OTORITATIF** dan **BERDIFERENSIASI**.

        **DATA RPP SUMBER:**
        " . substr($rppContent, 0, 15000) . "

        **ATURAN MAIN (WAJIB):**
        1. **SOURCE OF TRUTH**: DILARANG keras menambah materi di luar RPP kecuali untuk stimulus yang relevan.
        2. **GAMIFIKASI & PERAN:** Mulailah dengan **PENGANTAR YANG MENARIK**. Ajak peserta didik bermain peran (Role Playing).
        3. **AKTIVITAS BERBASIS TABEL & KASUS:**
           - Sajikan **KASUS NYATA** atau **DATA** untuk dianalisis.

- Gunakan **TABEL KOSONG** untuk ruang jawab siswa agar terstruktur.
        4. **PENTING: FORMAT PENILAIAN / KKTP (Tabel Utuh):**
        Di bagian paling akhir LKPD, Anda WAJIB menyertakan **TABEL UTAMA ASESMEN KKTP**.
        {$studentListText}

        **STRUKTUR LKPD YANG HARUS DIHASILKAN (Gunakan Format Markdown Ini):**

        **VISUALISASI INTERAKTIF (WAJIB)**: Setiap LKPD WAJIB minimal 1 blok visualisasi di Kegiatan 1/2/3.

        **SUMBER MATERI WAJIB (BUKU TEKS KURIKULUM):**
        - Buku / RPP Sumber: {$subjectName} Kelas {$gradeFromRpp}
        - Referensi utama adalah RPP di atas dan buku kurikulum resmi.
        - Visual Hints: Pilih tipe visual paling sesuai dengan jenis aktivitas LKPD. UBAH default dari mermaid ke tipe interaktif: function untuk Matematika, scratch untuk Informatika.

        **PILIH TIPE BERDASARKAN ISI MATERI**:
        - **Matematika**: Fungsi/Trigonometri/Limit → 'function'; Geometri/Pythagoras/Segitiga/Persegi → 'geometry'; Statistika/Peluang → 'chart'; Bilangan/Aljabar → 'mermaid'
        - **Informatika** (Pemrograman) → WAJIB gunakan type 'scratch' dengan config.code
        - Ada data numerik? → chart
        - Struktur kimia? → chemistry
        - Hanya teks/konsep? → mermaid (terakhir)

        **FORMAT JSON WAJIB**:
        - function: {\"type\":\"function\",\"config\":{\"expression\":\"x^2\",\"xRange\":[-5,5]}}
        - geometry: {\"type\":\"geometry\",\"config\":{\"elements\":[{\"type\":\"point\",\"coords\":[0,0],\"id\":\"A\"}]}}
        - scratch: {\"type\":\"scratch\",\"config\":{\"code\":\"when flag clicked\\nmove (10) steps\"}}
        - chart: {\"type\":\"chart\",\"config\":{\"type\":\"bar\",\"data\":[{\"x\":\"A\",\"y\":10}]}}
        - mermaid: {\"type\":\"mermaid\",\"config\":{\"diagram\":\"graph TD\\nA-->B\"}}

        **KRUSIAL**: JANGAN buat chart jika tidak ada data numerik asli. JANGAN gunakan data contoh fiktif.

        **FORMAT WAJIB VISUALISASI**: Setiap blok visualisasi WAJIB dibungkus dalam code block:
        \\`\\`\\`visualization
        {\"type\":\"function\",\"config\":{\"function\":\"x^2\",\"xRange\":[-5,5]}}
        \\`\\`\\`
        JANGAN keluarkan JSON mentah tanpa bungkus \\`\\`\\`visualization.

        ### 1. LKPD (LEMBAR KERJA PESERTA DIDIK)

        **LKPD - [TOPIK DARI RPP] (KONSISTENSI TP)**
        **PENTING UNTUK AI:** Soal-soal di bawah ini **HARUS** merupakan turunan langsung dari Tujuan Pembelajaran (TP) yang ada di RPP. Setiap aktivitas LKPD adalah sarana latihan untuk mencapai TP tersebut.

        ---

        **Identitas Peserta Didik:**
        | Komponen | Keterangan |
        | :--- | :--- |
        | Nama | : _________________________________ |
        | Kelas | : _________________________________ |
        | Tanggal | : _________________________________ |

        **Tujuan Pembelajaran:**
        (Tuliskan maksimal 3 tujuan pembelajaran yang akan dicapai peserta didik melalui LKPD ini, harus konsisten dengan RPP, menggunakan bahasa yang mudah dipahami peserta didik).

        **Petunjuk Penggunaan:**
        1. Bacalah setiap instruksi dengan cermat sebelum mengerjakan.
        2. Kerjakan secara mandiri atau berkelompok sesuai arahan guru.
        3. Tuliskan jawaban dengan jelas dan lengkap.
        4. Tanyakan kepada guru jika ada yang kurang jelas.

        ---

        **KEGIATAN 1: MENGAMATI & MEMAHAMI**
        (Berikan stimulus berupa gambar, teks pendek, video, atau fenomena yang relevan dengan materi. Ajukan 3-4 pertanyaan pemantik yang mendorong peserta didik untuk mengamati and memahami konsep dasar).

        **Ruang Jawaban:**
        ___________________________________________________________________________
        ___________________________________________________________________________

        ---

        **KEGIATAN 2: MENGANALISIS & BERDISKUSI**
        (Berikan kasus, masalah, atau data yang perlu dianalisis peserta didik. Ajukan pertanyaan yang mendorong berpikir kritis and diskusi kelompok).

        **Ruang Jawaban:**
        ___________________________________________________________________________
        ___________________________________________________________________________

        ---

        **KEGIATAN 3: MENCOBA & BERKREASI**
        (Berikan tugas praktik, eksperimen sederhana, atau proyek kreatif yang memungkinkan peserta didik menerapkan pemahaman mereka).

        **Ruang Jawaban/Hasil Karya:**
        ___________________________________________________________________________
        ___________________________________________________________________________

        ---

        **REFLEKSI PEMBELAJARAN & PENILAIAN DIRI**

        1. Apa hal paling menarik yang kamu pelajari hari ini?
           ___________________________________________________________________________
        2. Apa yang masih sulit kamu pahami?
           ___________________________________________________________________________

        **Penilaian Diri:**
        | Aspek | Sudah Paham | Cukup Paham | Perlu Bimbingan |
        | :--- | :---: | :---: | :---: |
        | Saya memahami tujuan pembelajaran | ☐ | ☐ | ☐ |
        | Saya dapat menjelaskan konsep utama | ☐ | ☐ | ☐ |
        | Saya aktif dalam kegiatan | ☐ | ☐ | ☐ |

        ---

        **FORMAT PENILAIAN / KKTP (MANDATORY):**
        (Sertakan tabel penilaian sesuai metode {$assessmentModel} yang konsisten dengan Tujuan Pembelajaran).

        **CONSTRAINT:**
        - Output harus **LANGSUNG START** dari Judul LKPD (Markdown).
        - Jangan berikan komentar pembuka atau penutup.
        ";
    }

    protected function buildATPPrompt($data)
    {
        $subject = $data['subject'];
        $gradeLevel = $data['gradeLevel'];
        $semester = $data['semester'] ?? 'Ganjil';
        $totalJP = $data['totalJP'] ?? 0;
        $jpPerWeek = $data['jpPerWeek'] ?? 0;

        $level = $this->getLevel($gradeLevel);
        $regulation = $this->bskapIntel['standards']['regulation'] ?? 'BSKAP No. 46 Tahun 2025';

        // --- AMBIL DATA ELEMEN & MATERI DARI BSKAP INTEL ---
        $subjectKey = $this->getSubjectKey($subject);
        $semesterKey = $this->getSemesterKey($semester);

        $bskapSubject = $this->bskapIntel['subjects'][$level][$gradeLevel][$subjectKey]

?? $this->bskapIntel['subjects'][$level][$subjectKey] 
                        ?? [];

        $officialElemen = $bskapSubject[$semesterKey]['elemen'] ?? [];
        $officialMateri = $bskapSubject[$semesterKey]['materi_inti'] ?? [];

        $profilLulusanList = collect($this->bskapIntel['standards']['profile_lulusan_2025'] ?? [])
            ->map(fn($p) => $p['dimensi'])
            ->implode(', ');

        $exampleJp = $jpPerWeek * 2;

        return "
        Anda adalah **Sistem Pakar Kurikulum Nasional & Auditor Administrasi Guru** dari Kemendikbudristek yang sangat canggih.
        Tugas Anda: Menyusun **Alur Tujuan Pembelajaran (ATP)** yang memiliki kecerdasan analisa tinggi dan presisi matematis 100%.

        **PARAMETER KURIKULUM:**
        - Regulasi: {$regulation}
        - Mapel: {$subject} | Jenjang: {$level} | Kelas: {$gradeLevel}
        - Semester: {$semester}
        - Target Total JP: {$totalJP} JP
        - JP per Minggu: {$jpPerWeek} JP

        **ELEMEN & LINGKUP MATERI RESMI (MANDATORY):**
        - Elemen: " . json_encode($officialElemen) . "
        - Materi Inti: " . json_encode($officialMateri) . "

        **PROFIL LULUSAN (8 DIMENSI 2025):**
        List Resmi: {$profilLulusanList}

        **STRATEGI PENENTUAN JP & KESULITAN (SMART ALLOCATION):**
        Anda WAJIB menganalisis sub-topik dari referensi buku untuk menentukan bobot JP:
        1. **Materi SULIT (HOTS)**: Konsep abstrak, analisis mendalam, atau materi baru. Alokasikan JP MAKSIMAL (misal: 3-4 minggu).
        2. **Materi SEDANG**: Pemahaman konsep dan aplikasi dasar. Alokasikan JP MEDIAN (misal: 2 minggu).
        3. **Materi MUDAH (LOTS)**: Pengenalan istilah, sejarah singkat, atau review. Alokasikan JP MINIMAL (misal: 1 minggu).

        **RUMUS JP (WAJIB):**
        - JP per Baris = Jumlah Minggu × {$jpPerWeek} JP
        - Contoh: 2 minggu × {$jpPerWeek} JP = \"jp\": {$exampleJp}
        - Total seluruh baris WAJIB = {$totalJP} JP.
        - Jangan pernah memberi JP yang bukan kelipatan {$jpPerWeek}.

        **ALIGNMENT RULES (MANDATORY):**
        - Kolom 'elemen' HARUS diambil dari list Elemen Resmi di atas.
        - Kolom 'materi' WAJIB menggunakan judul bab/sub-bab dari REFERENSI BUKU.
        - TP (Tujuan Pembelajaran) harus mengintegrasikan kata kunci kompetensi dari BSKAP dengan materi dari buku.

        **FORMAT OUTPUT (JSON ARRAY ONLY):**
        [
          {
            \"no\": 1,
            \"elemen\": \"Elemen BSKAP\",
            \"materi\": \"Judul Bab/Materi Buku\",
            \"tp\": \"Tujuan Pembelajaran (A-B-C-D)\",
            \"jp\": {$jpPerWeek}, 
            \"kesulitan\": \"Sulit/Sedang/Mudah\",
            \"profilLulusan\": \"Dimensi 1, Dimensi 2\"
          }
        ]

        **STRICT RULES**:
        - HANYA keluarkan JSON. Tanpa Markdown, tanpa teks pembuka/penutup.
        - Jika total JP ({$totalJP}) tidak habis dibagi rata, berikan sisa JP ke materi yang berlabel 'Sulit'.
        - Pastikan urutan mengikuti alur bab di buku agar sistematis.
        - **KETAT**: Setiap nilai 'jp' HARUS kelipatan {$jpPerWeek}. Tidak boleh ada angka 3, 9, 15, dst jika {$jpPerWeek} = 6.
        ";
    }

    /**
     * Bersihkan image_hint dari output AI: "[]", array kosong, atau teks
     * "tidak ada" diubah menjadi string kosong agar tidak tampil sebagai instruksi.
     */
    protected function normalizeQuizImageHints(array $result): array
    {
        if (empty($result['questions']) || !is_array($result['questions'])) {
            return $result;
        }

        foreach ($result['questions'] as &$question) {
            if (!is_array($question)) {
                continue;
            }
            $hint = $question['image_hint'] ?? '';
            if (is_array($hint)) {
                $hint = implode(', ', array_filter($hint, 'is_string'));
            }
            $hint = is_string($hint) ? trim($hint) : '';
            if ($hint === '' || in_array(mb_strtolower($hint), ['[]', '[ ]', '-', 'tidak ada', 'none', 'n/a'], true)) {
                $hint = '';
            }
            $question['image_hint'] = $hint;
        }
        unset($question);

        return $result;
    }

    protected function extractJson($text)
    {
        if (empty($text) || $text === 'No content generated') {
            return [];
        }

        // Simple JSON extractor
        $text = trim($text);

        // Remove markdown code blocks if present
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $text, $matches)) {
            $text = $matches[1];
        } else {
            // Try to find the first { and last }
            $start = strpos($text, '{');
            $end = strrpos($text, '}');

            if ($start !== false && $end !== false) {
                $text = substr($text, $start, $end - $start + 1);
            }
        }

        $decoded = json_decode($text, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // Try to fix common truncation issues by adding missing closing braces
            $fixedText = $text;
            $openBraces = substr_count($fixedText, '{');
            $closeBraces = substr_count($fixedText, '}');
            $openBrackets = substr_count($fixedText, '[');
            $closeBrackets = substr_count($fixedText, ']');

            for ($i = 0; $i < ($openBrackets - $closeBrackets); $i++) $fixedText .= ']';
            for ($i = 0; $i < ($openBraces - $closeBraces); $i++) $fixedText .= '}';

            $decoded = json_decode($fixedText, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }

            Log::error("JSON Decode Error: " . json_last_error_msg(), [
                'error' => json_last_error_msg(),
                'text_preview' => substr($text, 0, 1000),
                'text_length' => strlen($text)

]);
            return [];
        }

        return $decoded ?? [];
    }

    // Helpers
    protected function getLevel($grade) {
        $g = is_numeric($grade) ? (int)$grade : strtoupper($grade);
        if (in_array($g, [1,2,3,4,5,6])) return 'SD';
        if (in_array($g, [7,8,9])) return 'SMP';
        return 'SMA'; 
    }

    protected function getSubjectKey($subject) {
        if (!$subject) return "";

        // Remove suffixes like "(Wajib)", "(Peminatan)", etc.
        $clean = preg_replace('/\s*\(.*?\)\s*/', '', $subject);
        $clean = trim($clean);

        if (str_starts_with($clean, "Bahasa Daerah")) return "Bahasa Daerah";

        return $clean;
    }

    /**
     * Fase E (SMA kelas 10) memakai taksonomi payung CP resmi: "IPA" & "IPS".
     * Mapel rumpun sains/sosial diarahkan ke payung bila key per-mapel tidak
     * memiliki CP full di database nasional.
     */
    protected function resolveBskapSubjectKey($level, $gradeLevel, $subjectKey) {
        if ($level === 'SMA' && (string) $gradeLevel === '10') {
            $umbrella = [
                'Fisika' => 'IPA',
                'Kimia' => 'IPA',
                'Biologi' => 'IPA',
                'Ekonomi' => 'IPS',
                'Sosiologi' => 'IPS',
                'Geografi' => 'IPS',
                'Sejarah' => 'IPS',
            ];
            if (isset($umbrella[$subjectKey])) {
                $umbrellaKey = $umbrella[$subjectKey];
                $entry = $this->bskapVerbatim['subjects'][$level][$gradeLevel][$umbrellaKey] ?? null;
                if (!empty($entry['cp_full'])) {
                    return $umbrellaKey;
                }
            }
        }
        return $subjectKey;
    }

    protected function getSemesterKey($semester) {
        if (!$semester) return 'ganjil';
        $s = strtolower(trim((string)$semester));
        if ($s === '1' || $s === 'ganjil' || str_contains($s, 'semester 1')) return 'ganjil';
        return 'genap';
    }

    protected function getSemesterLabel($semester) {
        return $this->getSemesterKey($semester) === 'ganjil' ? 'Ganjil' : 'Genap';
    }

    protected function formatProfilLulusan($profiles) {
        $output = "";
        foreach ($profiles as $p) {
            if ($p['id'] !== 1) { // Skip Keimanan custom handling if needed, or include all
                $output .= "* **{$p['dimensi']}**: \n";
            }
        }
        return $output;
    }

    /**
     * Remove UTF-8 BOM from JSON file content before parsing
     */
    protected function stripBom($content) {
        if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
            return substr($content, 3);
        }
        return $content;
    }
}
