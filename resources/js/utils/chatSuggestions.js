// Rekomendasi percakapan lanjutan untuk chat Si Pintar.
// Sumber utama: saran yang dihasilkan AI pada jawaban terakhir (lihat
// AiGeneratorService::chatWithSuggestions). File ini hanya fallback saat AI
// tidak mengirim saran, misalnya pada riwayat chat lama atau saat gagal.
//
// Prinsip fallback: jangan menebak topik dari kata yang sekadar lewat.
// Satu topik harus dominan (>= 2 kemunculan) baru dipakai; sisanya diisi
// saran netral yang tetap masuk akal untuk jawaban apa pun.

const NEUTRAL = [
  'Jelaskan lebih sederhana',
  'Beri contoh penerapan di kelas',
  'Apa langkah praktis berikutnya?',
  'Buatkan versi ringkasnya',
  'Tolong buatkan format siap pakai',
];

const TOPIC_RULES = [
  {
    patterns: [/\brpp\b/gi, /modul ajar/gi, /rencana pelaksanaan/gi],
    suggestions: [
      'Sederhanakan RPP ini jadi 1 halaman',
      'Buatkan LKPD yang menyertai RPP ini',
      'Buat kisi-kisi penilaian dari RPP ini',
    ],
  },
  {
    patterns: [/\b(soal|kuis|ujian|asesmen)\b/gi, /pilihan ganda/gi, /kisi-kisi/gi, /\bhots\b/gi],
    suggestions: [
      'Buatkan kunci jawaban dan pembahasan',
      'Naikkan level soal jadi HOTS',
      'Buat versi soal yang lebih mudah',
    ],
  },
  {
    patterns: [/\b(nilai|rapor|remedial|kktp|kkm)\b/gi, /rata-rata/gi, /butir soal/gi],
    suggestions: [
      'Siapa siswa yang perlu remedial?',
      'Buat rekap nilai per kelas',
      'Beri strategi menaikkan nilai rendah',
    ],
  },
  {
    patterns: [/\b(absen|absensi|kehadiran|alpa)\b/gi, /\bizin\b/gi, /\bsakit\b/gi],
    suggestions: [
      'Siapa siswa yang paling sering alpa?',
      'Buat rekap kehadiran bulan ini',
      'Beri saran penanganan siswa sering absen',
    ],
  },
  {
    patterns: [/\b(jurnal|refleksi)\b/gi],
    suggestions: [
      'Rangkum jurnal minggu ini',
      'Beri saran perbaikan dari jurnal saya',
      'Buat catatan refleksi untuk kepala sekolah',
    ],
  },
  {
    patterns: [/\batp\b/gi, /alur tujuan/gi],
    suggestions: [
      'Pecah ATP jadi per pertemuan',
      'Sesuaikan ATP dengan jumlah JP saya',
      'Buatkan asesmen formatif tiap tujuan',
    ],
  },
  {
    patterns: [/\b(pelanggaran|disiplin|sanksi)\b/gi, /\bpoin\b/gi],
    suggestions: [
      'Buat surat panggilan orang tua',
      'Susun program pembinaan karakter',
      'Rangkum pelanggaran per kelas',
    ],
  },
  {
    patterns: [/bahan ajar/gi, /\bhandout\b/gi, /\blkpd\b/gi],
    suggestions: [
      'Kembangkan materi ini jadi bahan ajar',
      'Buat slide ringkas dari materi ini',
      'Buatkan contoh soal dari materi ini',
    ],
  },
  {
    patterns: [/\b(jadwal|piket)\b/gi, /jam pelajaran/gi],
    suggestions: [
      'Bantu susun jadwal mengajar minggu ini',
      'Cek potensi bentrok jadwal saya',
      'Buat jadwal piket kelas',
    ],
  },
  {
    patterns: [/\b(laporan|administrasi|surat)\b/gi, /\bdokumen\b/gi],
    suggestions: [
      'Buatkan draf laporannya',
      'Ringkas laporan jadi 1 halaman',
      'Buat format surat resminya',
    ],
  },
  {
    patterns: [/orang tua/gi, /\bwali murid\b/gi],
    suggestions: [
      'Buat pesan singkat untuk orang tua',
      'Susun agenda pertemuan orang tua',
      'Beri saran komunikasi dengan orang tua',
    ],
  },
  {
    patterns: [/\bkurikulum\b/gi, /\bbskap\b/gi, /capaian pembelajaran/gi, /\bcp\b/gi],
    suggestions: [
      'Jelaskan CP ini dalam bahasa sederhana',
      'Turunkan CP jadi tujuan pembelajaran',
      'Buat ATP dari CP ini',
    ],
  },
  {
    patterns: [/profil pelajar/gi, /profil lulusan/gi, /\bp5\b/gi, /\bproyek\b/gi],
    suggestions: [
      'Buat asesmen profil pelajar',
      'Beri ide proyek P5 yang relevan',
      'Susun rubrik penilaian proyek',
    ],
  },
  {
    patterns: [/deep learning/gi, /\bpedagogi/gi, /mindful|meaningful|joyful/gi],
    suggestions: [
      'Beri contoh penerapan di kelas',
      'Susun langkah pembelajarannya',
      'Buat diferensiasi untuk siswa beragam',
    ],
  },
  {
    patterns: [/ice breaking/gi, /\bmotivasi\b/gi, /permainan/gi],
    suggestions: [
      'Beri 3 ide ice breaking singkat',
      'Buat permainan yang menguatkan materi',
      'Susun aktivitas pembuka 5 menit',
    ],
  },
];

const normalize = (text) => String(text || '').toLowerCase().replace(/\s+/g, ' ').trim();

const scoreRule = (rule, text) => rule.patterns.reduce((total, pattern) => {
  const matches = text.match(pattern);
  return total + (matches ? matches.length : 0);
}, 0);

/**
 * Tentukan 3 rekomendasi lanjutan dari teks jawaban terakhir Si Pintar.
 * @param {string} assistantText - Jawaban terakhir model.
 * @param {string} userText - Pesan terakhir user (agar tidak mengulang).
 * @param {number} seed - Biasanya jumlah pesan, untuk merotasi saran netral.
 * @param {number} limit - Maksimal saran.
 * @returns {string[]}
 */
export function getChatSuggestions(assistantText = '', userText = '', seed = 0, limit = 3) {
  const text = String(assistantText || '');
  const skip = normalize(userText);
  const result = [];

  const push = (suggestion) => {
    const key = normalize(suggestion);
    if (!key || key === skip) return;
    if (result.some((item) => normalize(item) === key)) return;
    result.push(suggestion);
  };

  if (!text.trim()) return [];

  // Pilih SATU topik yang paling dominan; jangan campur beberapa topik.
  let bestRule = null;
  let bestScore = 0;
  for (const rule of TOPIC_RULES) {
    const score = scoreRule(rule, text);
    if (score > bestScore) {
      bestScore = score;
      bestRule = rule;
    }
  }

  if (bestRule && bestScore >= 2) {
    bestRule.suggestions.slice(0, 2).forEach(push);
  }

  const offset = Math.abs(Number(seed) || 0) % NEUTRAL.length;
  for (let i = 0; i < NEUTRAL.length && result.length < limit; i += 1) {
    push(NEUTRAL[(offset + i) % NEUTRAL.length]);
  }

  return result.slice(0, limit);
}

export default getChatSuggestions;
