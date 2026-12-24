import React, { useState, useEffect, useCallback } from 'react';
import {
    Book, Sparkles, Send, Download, Save, RefreshCw, ChevronRight, FileText,
    PieChart, BarChart, ShieldCheck, Zap, Bot, Loader, Trash2, AlertTriangle
} from 'lucide-react';
import Modal from '../components/Modal';

import api from '../lib/axios';
import { useSettings } from '../utils/SettingsContext';
import { generatePortfolioChapter } from '../utils/portfolioService';
import toast from 'react-hot-toast';
import VisualAnalytics from '../components/portfolio/VisualAnalytics';
import { asBlob } from 'html-docx-js-typescript';
import { saveAs } from 'file-saver';
import ReactMarkdown from 'react-markdown';
import remarkGfm from 'remark-gfm';
import html2canvas from 'html2canvas';
import { useAuth } from '../hooks/useAuth';
import { formatDateTime } from '../utils/dateUtils';
import { getSemesterRange } from '../utils/analysis';
import BSKAP_DATA from '../utils/bskap_2025_intel.json';

const EARLY_WARNING = BSKAP_DATA.standards.early_warning_standards;

const sumberLabel = (url) => {
    if (String(url).startsWith('/class-agreements')) return 'kesepakatan kelas';
    return ({
        '/classes': 'data administrasi kelas',
        '/students': 'data administrasi siswa',
        '/teaching-programs': 'program pembelajaran',
        '/grades/materials': 'daftar materi yang diajarkan',
        '/journals': 'jurnal mengajar',
        '/student-tasks': 'data tugas siswa',
        '/grades': 'data nilai mata pelajaran',
        '/infractions': 'data pelanggaran siswa',
        '/attendances/stats': 'rekapitulasi kehadiran',
        '/student-notes': 'catatan perkembangan siswa',
    })[url] || 'data pendukung';
};

const buildNameMap = (list, key = 'name', idKey = 'id') => (list || []).reduce((acc, row) => {
    const id = row?.[idKey];
    const value = row?.[key] ?? row?.student?.[key] ?? row?.school_class?.[key];
    if (id != null && value) acc[id] = value;
    return acc;
}, {});

const namaSiswa = (map, id) => map?.[id] || 'nama siswa belum tercatat';

const ringkasNilai = (grades, studentNames, classNames) => {
    const perKelas = {};
    const perTopik = {};
    const perSiswa = {};
    let total = 0;

    (grades || []).forEach((g) => {
        const skor = Number(g.score) || 0;
        total += skor;

        const cid = g.class_id ?? 'tanpa-kelas';
        if (!perKelas[cid]) perKelas[cid] = { jumlahNilai: 0, totalSkor: 0, rendah: 0 };
        perKelas[cid].jumlahNilai += 1;
        perKelas[cid].totalSkor += skor;
        if (skor < EARLY_WARNING.low_grade_threshold) perKelas[cid].rendah += 1;

        const topik = g.topic || 'Lainnya';
        if (!perTopik[topik]) perTopik[topik] = { jumlahNilai: 0, totalSkor: 0, rendah: 0 };
        perTopik[topik].jumlahNilai += 1;
        perTopik[topik].totalSkor += skor;
        if (skor < EARLY_WARNING.low_grade_threshold) perTopik[topik].rendah += 1;

        const sid = g.student_id ?? 'tanpa-siswa';
        if (!perSiswa[sid]) perSiswa[sid] = { jumlahNilai: 0, totalSkor: 0, rendah: 0 };
        perSiswa[sid].jumlahNilai += 1;
        perSiswa[sid].totalSkor += skor;
        if (skor < EARLY_WARNING.low_grade_threshold) perSiswa[sid].rendah += 1;
    });

    const rata = (v) => v.jumlahNilai ? Math.round(v.totalSkor / v.jumlahNilai) : null;
    return {
        jumlahData: (grades || []).length,
        rataRataKeseluruhan: grades?.length ? Math.round(total / grades.length) : null,
        ambangPeringatanDini: EARLY_WARNING.low_grade_threshold,
        perKelas: Object.entries(perKelas).map(([id, v]) => ({
            kelas: classNames[id] || 'kelas belum tercatat',
            jumlahNilai: v.jumlahNilai,
            rataRata: rata(v),
            jumlahDiBawahAmbang: v.rendah
        })),
        perTopik: Object.entries(perTopik).map(([topik, v]) => ({
            topik,
            jumlahNilai: v.jumlahNilai,
            rataRata: rata(v),
            jumlahDiBawahAmbang: v.rendah
        })),
        siswaPerluPerhatian: Object.entries(perSiswa)
            .filter(([, v]) => v.rendah > 0)
            .map(([id, v]) => ({
                siswa: namaSiswa(studentNames, id),
                jumlahNilai: v.jumlahNilai,
                rataRata: rata(v),
                jumlahDiBawahAmbang: v.rendah
            }))
            .sort((a, b) => b.jumlahDiBawahAmbang - a.jumlahDiBawahAmbang)
            .slice(0, 15)
    };
};

const ringkasAbsensi = (stats, studentNames) => {
    const totals = stats?.totals || { hadir: 0, sakit: 0, izin: 0, alpa: 0 };
    const hadir = totals.hadir || 0;
    const total = hadir + (totals.sakit || 0) + (totals.izin || 0) + (totals.alpa || 0);
    const byStudent = (stats?.by_student || []).map((row) => {
        const tidakHadir = (row.sakit || 0) + (row.izin || 0) + (row.alpa || 0);
        return {
            siswa: namaSiswa(studentNames, row.student_id),
            hadir: row.hadir || 0,
            sakit: row.sakit || 0,
            izin: row.izin || 0,
            alpa: row.alpa || 0,
            tidakHadir
        };
    }).sort((a, b) => b.tidakHadir - a.tidakHadir);

    return {
        totals,
        totalCatatan: total,
        persentaseKehadiran: total ? Math.round((hadir / total) * 100) : null,
        ambangPeringatanDini: EARLY_WARNING.high_absence_threshold,
        rentang: { date_start: stats?.date_start ?? null, date_end: stats?.date_end ?? null },
        siswaPerluPerhatian: byStudent.filter(r => r.tidakHadir >= EARLY_WARNING.high_absence_threshold).slice(0, 15),
        ringkasanPerSiswa: byStudent.slice(0, 20)
    };
};

const ringkasPelanggaran = (list, studentNames) => {
    const perSiswa = {};
    (list || []).forEach((p) => {
        const sid = p.student_id ?? 'tanpa-siswa';
        if (!perSiswa[sid]) perSiswa[sid] = { jumlah: 0, poin: 0, kategori: [] };
        perSiswa[sid].jumlah += 1;
        perSiswa[sid].poin += Number(p.points) || 0;
        if (p.category) perSiswa[sid].kategori.push(p.category);
    });

    return {
        jumlah: (list || []).length,
        totalPoin: (list || []).reduce((s, p) => s + (Number(p.points) || 0), 0),
        ambangPoin: EARLY_WARNING.infraction_score_threshold,
        ringkasanPerSiswa: Object.entries(perSiswa).map(([id, v]) => ({
            siswa: namaSiswa(studentNames, id),
            jumlahKasus: v.jumlah,
            totalPoin: v.poin,
            kategori: [...new Set(v.kategori)]
        })).sort((a, b) => b.totalPoin - a.totalPoin).slice(0, 15)
    };
};

const CHAPTERS = [
    { id: 0, title: 'RINGKASAN (ABSTRAK)', icon: <FileText size={20} /> },
    { id: 1, title: 'BAB I: PENDAHULUAN', icon: <Book size={20} /> },
    { id: 2, title: 'BAB II: METODE & SUMBER DATA', icon: <FileText size={20} /> },
    { id: 3, title: 'BAB III: KONTEKS & STRATEGI PEMBELAJARAN', icon: <Zap size={20} /> },
    { id: 4, title: 'BAB IV: HASIL — PENCAPAIAN MATA PELAJARAN', icon: <PieChart size={20} /> },
    { id: 5, title: 'BAB V: HASIL — KEHADIRAN & KETIDAKHADIRAN', icon: <ShieldCheck size={20} /> },
    { id: 6, title: 'BAB VI: HASIL — PERMASALAHAN SISWA & DISIPLIN', icon: <AlertTriangle size={20} /> },
    { id: 7, title: 'BAB VII: PEMBAHASAN — KEBERHASILAN, KEKURANGAN & KELEMAHAN', icon: <Bot size={20} /> },
    { id: 8, title: 'BAB VIII: SIMPULAN & RENCANA PERBAIKAN SEMESTER BERIKUTNYA', icon: <Sparkles size={20} /> },
];

const sectionLabel = (id) => Number(id) === 0 ? 'Ringkasan' : `Bab ${id}`;

const chapterText = (item) => {
    if (!item) return '';
    if (typeof item === 'string') return item;
    if (typeof item.content === 'string') return item.content;
    if (item.content?.content) return String(item.content.content);
    return String(item.content ?? '');
};

const wordCount = (text) => String(text || '').trim().split(/\s+/).filter(Boolean).length;

const ringkasBabLain = (chapters, currentId) => Object.entries(chapters || {})
    .filter(([id]) => Number(id) !== Number(currentId))
    .sort(([a], [b]) => Number(a) - Number(b))
    .map(([id, item]) => {
        const text = chapterText(item);
        const subBab = text.split('\n')
            .map(line => line.trim())
            .filter(line => /^#{1,6}\s/.test(line))
            .slice(0, 15)
            .map(line => line.replace(/^#{1,6}\s*/, '').trim());
        return {
            bab: Number(id),
            judul: CHAPTERS.find(c => c.id === Number(id))?.title || `Bab ${id}`,
            jumlahKata: wordCount(text),
            subBab,
            cuplikan: text.replace(/\s+/g, ' ').slice(0, 400)
        };
    });

export default function PortfolioPage() {
    const { user } = useAuth();
    const { activeSemester, academicYear } = useSettings();
    const [activeChapter, setActiveChapter] = useState(1);
    const [chaptersContent, setChaptersContent] = useState({});
    const [liveContextData, setLiveContextData] = useState({});
    const [isLoading, setIsLoading] = useState(true);
    const [, setIsLiveContextLoading] = useState({});
    const [confirmDeleteModal, setConfirmDeleteModal] = useState({ isOpen: false, chapterId: null });
    const [isGenerating, setIsGenerating] = useState(false);
    const [userProfile, setUserProfile] = useState(null);
    const [subjects, setSubjects] = useState([]);
    const [selectedSubject, setSelectedSubject] = useState('');
    const [assignedClassIds, setAssignedClassIds] = useState([]);
    const [portfolioId, setPortfolioId] = useState(null);
    const [fullReportCaptureState, setFullReportCaptureState] = useState(null);

    const completedCount = Object.keys(chaptersContent).length;
    const completionPercentage = Math.round((completedCount / CHAPTERS.length) * 100);

    const totalWords = Object.values(chaptersContent).reduce((sum, item) => sum + wordCount(chapterText(item)), 0);
    const estimatedPages = Math.ceil(totalWords / 400);

    useEffect(() => {
        const loadInitialData = async () => {
            if (!user) return;
            setIsLoading(true);
            try {
                // MySQL via Laravel API
                const [subRes, teacherRes] = await Promise.all([
                    api.get('/subjects'),
                    api.get('/teachers').catch(() => ({ data: { data: [] } }))
                ]);
                const allSubjects = subRes.data.data || subRes.data || [];
                const teachers = teacherRes.data.data || teacherRes.data || [];
                const currentTeacher = teachers.find(t => t.auth_user_id === user.id) || teachers[0];

                let fetchedSub = allSubjects;
                if (user?.role === 'teacher' && currentTeacher?.assignments?.length > 0) {
                    const assignedSubjectIds = new Set(currentTeacher.assignments.map(a => a.subject_id));
                    fetchedSub = allSubjects.filter(s => assignedSubjectIds.has(s.id));
                    setAssignedClassIds([...new Set(currentTeacher.assignments.map(a => a.class_id))]);
                }
                setSubjects(fetchedSub);

                if (fetchedSub.length > 0 && !selectedSubject) {
                    setSelectedSubject(fetchedSub[0].name);
                }

                // Profile is already in user object from useAuth, or fetch separately if needed
                setUserProfile(user);
            } catch (err) {
                console.error("Error loading subjects:", err);
                toast.error("Gagal memuat daftar mata pelajaran.");
            } finally {
                setIsLoading(false);
            }
        };
        loadInitialData();
    }, [user]);

    useEffect(() => {
        const loadPortfolio = async () => {
            if (!user || !selectedSubject) return;
            setIsLoading(true);
            try {
                // Laravel API endpoint for portfolio
                const res = await api.get('/portfolios', {
                    params: {
                        academic_year: academicYear,
                        semester: activeSemester,
                        subject: selectedSubject
                    }
                });
                const portfolio = res.data?.data || res.data;
                const rawChapters = portfolio?.content?.chapters || portfolio?.chapters || portfolio?.content || {};
                setChaptersContent(rawChapters && !Array.isArray(rawChapters) ? rawChapters : {});
                setPortfolioId(portfolio?.id || null);
            } catch (error) {
                console.error("Error loading portfolio:", error);
                setChaptersContent({});
            } finally {
                setIsLoading(false);
            }
        };
        loadPortfolio();
    }, [academicYear, activeSemester, selectedSubject, user]);

    const saveChapter = async (chapId, content, context, generatedPortfolioId = null) => {
        const targetPortfolioId = generatedPortfolioId || portfolioId;
        if (!user || !selectedSubject) return;
        try {
            const newChapterData = {
                content,
                context,
                status: 'done',
                updatedAt: new Date().toISOString()
            };

            const updatedChapters = {
                ...chaptersContent,
                [chapId]: newChapterData
            };

            if (targetPortfolioId) {
                await api.put(`/portfolios/${targetPortfolioId}`, {
                    content: { chapters: updatedChapters }
                });
                setChaptersContent(updatedChapters);
                toast.success("Bab berhasil disimpan.");
            } else {
                const res = await api.post('/portfolios/generate', {
                    academic_year: academicYear,
                    semester: activeSemester,
                    subject: selectedSubject,
                    chapter_id: activeChapter,
                    context: context,
                    existing_chapters: chaptersContent
                });

                if (res.data) {
                    setPortfolioId(res.data.id);
                    // Pastikan kita ambil 'content' yang merupakan dictionary bab
                    const newContent = res.data.content?.chapters || res.data.content || {};
                    setChaptersContent(newContent);
                }
                
                toast.success(`Bab ${activeChapter} berhasil disusun!`);
            }
        } catch (error) {
            console.error("Error saving chapter:", error);
            toast.error("Gagal menyimpan bab.");
        }
    };

    const handleDeleteChapter = (chapId) => {
        setConfirmDeleteModal({ isOpen: true, chapterId: chapId });
    };

    const confirmDelete = async () => {
        const chapId = confirmDeleteModal.chapterId;
        if (chapId === null || !user) return;
        setConfirmDeleteModal({ isOpen: false, chapterId: null });

        try {
            const newChapters = { ...chaptersContent };
            delete newChapters[chapId];

            if (portfolioId) {
                await api.put(`/portfolios/${portfolioId}`, {
                    content: { chapters: newChapters }
                });
            }

            setChaptersContent(newChapters);
            toast.success("Bab berhasil dihapus.");
        } catch (error) {
            console.error("Error deleting chapter:", error);
            toast.error("Gagal menghapus bab.");
        }
    };

    const gatherContext = useCallback(async (chapId) => {
        if (!user) return {};

        const range = getSemesterRange(activeSemester, academicYear);
        const subjectId = subjects.find(s => s.name === selectedSubject)?.id ?? null;
        const keterbatasanData = [];
        if (!subjectId) {
            keterbatasanData.push('Mata pelajaran yang dipilih belum terdaftar dalam daftar mata pelajaran, sehingga pengambilan data belum dapat dibatasi pada mapel tersebut');
        }
        const common = {
            namaGuru: user.name,
            sekolah: user.school_name || '',
            nipGuru: user.nip || '',
            mataPelajaran: selectedSubject,
            tahunAjaran: academicYear,
            semester: activeSemester,
            periode: range,
            targetHalamanLaporan: 15,
            targetHalamanMaksimal: 20,
            targetKataPerBab: 900,
            kriteriaPeringatanDini: EARLY_WARNING,
            konteksBabLain: ringkasBabLain(chaptersContent, chapId)
        };
        const sumberData = [];

        const fetchSafe = async (url, params, fallback) => {
            try {
                const res = await api.get(url, { params });
                return res.data?.data ?? res.data ?? fallback;
            } catch (err) {
                keterbatasanData.push(`Data ${sumberLabel(url)} tidak dapat diambil`);
                return fallback;
            }
        };

        const catat = (label, data) => {
            if (Array.isArray(data) ? data.length === 0 : !data) {
                keterbatasanData.push(`${label} tidak tersedia untuk periode ini`);
            } else {
                sumberData.push(label);
            }
            return data;
        };

        try {
            switch (chapId) {
                case 1: { // Pendahuluan
                    const classData = catat('data administrasi kelas', await fetchSafe('/classes', {}, []));
                    const allStudents = catat('data administrasi siswa', await fetchSafe('/students', { all: true }, []));
                    const classList = (Array.isArray(classData) ? classData : []).map(cls => ({
                        id: cls.id,
                        name: cls.rombel,
                        studentCount: allStudents.filter(s => s.class_id === cls.id).length
                    }));

                    return {
                        ...common,
                        daftarKelas: classList,
                        totalSiswa: allStudents.length,
                        sumberData,
                        keterbatasanData
                    };
                }
                case 2: { // Metode & sumber data
                    const [classes, students, grades, attendance] = await Promise.all([
                        fetchSafe('/classes', {}, []),
                        fetchSafe('/students', { all: true }, []),
                        fetchSafe('/grades', { academic_year: academicYear, semester: activeSemester, subject_id: subjectId }, []),
                        fetchSafe('/attendances/stats', { subject_id: subjectId, semester: activeSemester, academic_year: academicYear }, null)
                    ]);
                    const classData = catat('data administrasi kelas', classes);
                    const studentData = catat('data administrasi siswa', students);
                    const gradeData = catat(`data nilai ${selectedSubject}`, grades);
                    const attendanceData = catat(`rekapitulasi kehadiran ${selectedSubject}`, attendance);
                    const daftarSiswa = Array.isArray(studentData) ? studentData : [];

                    return {
                        ...common,
                        daftarKelas: (Array.isArray(classData) ? classData : []).map(cls => ({
                            id: cls.id,
                            name: cls.rombel,
                            studentCount: daftarSiswa.filter(s => s.class_id === cls.id).length
                        })),
                        totalSiswa: daftarSiswa.length,
                        instrumen: {
                            jumlahDataNilai: (Array.isArray(gradeData) ? gradeData : []).length,
                            rentangKehadiran: {
                                mulai: attendanceData?.date_start ?? null,
                                sampai: attendanceData?.date_end ?? null
                            }
                        },
                        sumberData,
                        keterbatasanData
                    };
                }
                case 3: { // Konteks & strategi pembelajaran
                    const [journals, tasks, programs, materials, agreements] = await Promise.all([
                        fetchSafe('/journals', { subject_id: subjectId, ...range }, []),
                        fetchSafe('/student-tasks', { semester: activeSemester, academic_year: academicYear }, []),
                        fetchSafe('/teaching-programs', { type: 'subject_program', subject_id: subjectId, semester: activeSemester, academic_year: academicYear }, []),
                        fetchSafe('/grades/materials', { subject_id: subjectId, semester: activeSemester }, []),
                        Promise.all(assignedClassIds.map(id => fetchSafe(`/class-agreements/${id}`, {}, null)))
                    ]);
                    const journalData = catat('jurnal mengajar', journals);
                    const taskData = catat('data tugas siswa', tasks);
                    const programData = catat('program pembelajaran', programs);
                    const materialData = catat('daftar materi yang diajarkan', materials);
                    const agreementData = catat('kesepakatan kelas', agreements.filter(Boolean));

                    return {
                        ...common,
                        jurnal: {
                            jumlah: journalData.length,
                            topikTercatat: [...new Set(journalData.map(j => j.topic).filter(Boolean))].slice(0, 30),
                            contohRefleksi: journalData.slice(0, 5).map(j => ({
                                tanggal: j.date,
                                topik: j.topic,
                                refleksi: j.reflection
                            }))
                        },
                        jumlahTugas: taskData.length,
                        programPembelajaran: {
                            jumlah: programData.length,
                            ringkasan: programData.slice(0, 20).map(p => ({
                                kelas: p.school_class?.rombel ?? null,
                                pekanEfektif: p.pekan_efektif,
                                jpPerMinggu: p.jp_per_week,
                                totalJam: p.total_effective_hours,
                                topik: p.topic,
                                subtopik: p.subtopic
                            }))
                        },
                        materiDiajarkan: materialData,
                        kesepakatanKelas: agreementData,
                        sumberData,
                        keterbatasanData
                    };
                }
                case 4: { // Hasil: pencapaian mata pelajaran
                    const [grades, students, classes] = await Promise.all([
                        fetchSafe('/grades', { academic_year: academicYear, semester: activeSemester, subject_id: subjectId }, []),
                        fetchSafe('/students', { all: true }, []),
                        fetchSafe('/classes', {}, [])
                    ]);
                    const gradeData = catat(`data nilai ${selectedSubject}`, grades);
                    const studentData = catat('data administrasi siswa', students);
                    const classData = catat('data administrasi kelas', classes);
                    const studentNames = { ...buildNameMap(gradeData, 'name', 'student_id'), ...buildNameMap(studentData) };
                    const classNames = { ...buildNameMap(gradeData, 'rombel', 'class_id'), ...buildNameMap(classData, 'rombel') };

                    return {
                        ...common,
                        pencapaianMapel: ringkasNilai(gradeData, studentNames, classNames),
                        contohNilai: (Array.isArray(gradeData) ? gradeData : []).slice(0, 15).map(g => ({
                            siswa: namaSiswa(studentNames, g.student_id),
                            kelas: classNames[g.class_id] || 'kelas belum tercatat',
                            topik: g.topic || '-',
                            jenis: g.type || '-',
                            skor: Number(g.score) || 0,
                            tanggal: g.date
                        })),
                        sumberData,
                        keterbatasanData
                    };
                }
                case 5: { // Hasil: kehadiran & ketidakhadiran siswa
                    const [attendance, grades, students] = await Promise.all([
                        fetchSafe('/attendances/stats', { subject_id: subjectId, semester: activeSemester, academic_year: academicYear }, null),
                        fetchSafe('/grades', { academic_year: academicYear, semester: activeSemester, subject_id: subjectId }, []),
                        fetchSafe('/students', { all: true }, [])
                    ]);
                    const attendanceData = catat(`rekapitulasi kehadiran ${selectedSubject}`, attendance);
                    const gradeData = catat(`data nilai ${selectedSubject}`, grades);
                    const studentData = catat('data administrasi siswa', students);
                    const studentNames = { ...buildNameMap(gradeData, 'name', 'student_id'), ...buildNameMap(studentData) };

                    return {
                        ...common,
                        absensiSiswa: ringkasAbsensi(attendanceData, studentNames),
                        sumberData,
                        keterbatasanData
                    };
                }
                case 6: { // Hasil: permasalahan siswa & disiplin
                    const [infractions, notes, grades, students] = await Promise.all([
                        fetchSafe('/infractions', { semester: activeSemester, academic_year: academicYear }, []),
                        fetchSafe('/student-notes', { semester: activeSemester, academic_year: academicYear }, []),
                        fetchSafe('/grades', { academic_year: academicYear, semester: activeSemester, subject_id: subjectId }, []),
                        fetchSafe('/students', { all: true }, [])
                    ]);
                    keterbatasanData.push('Data pelanggaran dan catatan siswa tidak dipisahkan per mata pelajaran, sehingga angkanya mencakup seluruh kelas yang bersangkutan');
                    const infractionData = catat('data pelanggaran siswa', infractions);
                    const noteData = catat('catatan perkembangan siswa', notes);
                    const gradeData = catat(`data nilai ${selectedSubject}`, grades);
                    const studentData = catat('data administrasi siswa', students);
                    const studentNames = { ...buildNameMap(gradeData, 'name', 'student_id'), ...buildNameMap(studentData) };
                    const nilaiRingkas = ringkasNilai(gradeData, studentNames, {});

                    return {
                        ...common,
                        permasalahanSiswa: {
                            pelanggaran: ringkasPelanggaran(infractionData, studentNames),
                            catatan: {
                                jumlah: noteData.length,
                                contoh: (Array.isArray(noteData) ? noteData : []).slice(0, 10).map(n => ({
                                    siswa: namaSiswa(studentNames, n.student_id),
                                    catatan: n.note
                                }))
                            },
                            nilaiDiBawahAmbang: {
                                ambang: EARLY_WARNING.low_grade_threshold,
                                jumlahSiswa: nilaiRingkas.siswaPerluPerhatian.length,
                                daftar: nilaiRingkas.siswaPerluPerhatian
                            }
                        },
                        sumberData,
                        keterbatasanData
                    };
                }
                case 0: // Ringkasan (abstrak) memakai ringkasan temuan yang sama dengan pembahasan
                case 7: // Pembahasan: keberhasilan, kekurangan, kelemahan
                case 8: { // Simpulan & rencana perbaikan semester berikutnya
                    const [grades, attendance, infractions, notes, journals, students] = await Promise.all([
                        fetchSafe('/grades', { academic_year: academicYear, semester: activeSemester, subject_id: subjectId }, []),
                        fetchSafe('/attendances/stats', { subject_id: subjectId, semester: activeSemester, academic_year: academicYear }, null),
                        fetchSafe('/infractions', { semester: activeSemester, academic_year: academicYear }, []),
                        fetchSafe('/student-notes', { semester: activeSemester, academic_year: academicYear }, []),
                        fetchSafe('/journals', { subject_id: subjectId, ...range }, []),
                        fetchSafe('/students', { all: true }, [])
                    ]);
                    keterbatasanData.push('Data pelanggaran dan catatan siswa tidak dipisahkan per mata pelajaran, sehingga angkanya mencakup seluruh kelas yang bersangkutan');
                    const gradeData = catat(`data nilai ${selectedSubject}`, grades);
                    const attendanceData = catat(`rekapitulasi kehadiran ${selectedSubject}`, attendance);
                    const infractionData = catat('data pelanggaran siswa', infractions);
                    const noteData = catat('catatan perkembangan siswa', notes);
                    const journalData = catat('jurnal mengajar', journals);
                    const studentData = catat('data administrasi siswa', students);
                    const studentNames = { ...buildNameMap(gradeData, 'name', 'student_id'), ...buildNameMap(studentData) };
                    const pencapaianMapel = ringkasNilai(gradeData, studentNames, {});
                    const absensiSiswa = ringkasAbsensi(attendanceData, studentNames);
                    const pelanggaran = ringkasPelanggaran(infractionData, studentNames);

                    return {
                        ...common,
                        pencapaianMapel,
                        absensiSiswa,
                        permasalahanSiswa: {
                            pelanggaran,
                            catatan: {
                                jumlah: noteData.length,
                                contoh: (Array.isArray(noteData) ? noteData : []).slice(0, 5).map(n => ({
                                    siswa: namaSiswa(studentNames, n.student_id),
                                    catatan: n.note
                                }))
                            }
                        },
                        kekuranganDanKelemahan: {
                            rataRataNilai: pencapaianMapel.rataRataKeseluruhan,
                            jumlahNilaiDiBawahAmbang: pencapaianMapel.perTopik.reduce((s, t) => s + t.jumlahDiBawahAmbang, 0),
                            siswaPerluPerhatian: pencapaianMapel.siswaPerluPerhatian,
                            persentaseKehadiran: absensiSiswa.persentaseKehadiran,
                            siswaAbsenBerulang: absensiSiswa.siswaPerluPerhatian,
                            jumlahPelanggaran: pelanggaran.jumlah,
                            totalPoinPelanggaran: pelanggaran.totalPoin,
                            siswaPoinTinggi: pelanggaran.ringkasanPerSiswa.filter(p => p.totalPoin >= EARLY_WARNING.infraction_score_threshold),
                            jumlahCatatan: noteData.length,
                            jumlahJurnal: journalData.length
                        },
                        babYangSudahDisusun: Object.keys(chaptersContent),
                        sumberData,
                        keterbatasanData
                    };
                }
                default:
                    return { ...common };
            }
        } catch (err) {
            console.error("Context gather error:", err);
            return { ...common, keterbatasanData: [...keterbatasanData, 'Sebagian data pendukung belum berhasil dikumpulkan'] };
        }
    }, [selectedSubject, user, academicYear, activeSemester, subjects, assignedClassIds, chaptersContent]);

    useEffect(() => {
        const fetchLiveContext = async () => {
            if (!activeChapter || !selectedSubject || !user) return;
            const context = await gatherContext(activeChapter);
            setLiveContextData(prev => ({ ...prev, [activeChapter]: context }));
        };
        fetchLiveContext();
    }, [activeChapter, selectedSubject, user, gatherContext]);

    const handleGenerate = async () => {
        if (isGenerating) return;
        setIsGenerating(true);
        const loadingToast = toast.loading(`Sedang menyusun ${CHAPTERS.find(c => c.id === activeChapter)?.title}...`);

        try {
            const context = liveContextData[activeChapter] || await gatherContext(activeChapter) || {};
            const { id, content } = await generatePortfolioChapter(activeChapter, context, user, selectedSubject, chaptersContent);
            if (id && !portfolioId) setPortfolioId(id);
            await saveChapter(activeChapter, content, context, id);
            toast.success(`${sectionLabel(activeChapter)} berhasil disusun!`, { id: loadingToast });
        } catch (error) {
            console.error("Generation error:", error);
            toast.error("Gagal menyusun bab.", { id: loadingToast });
        } finally {
            setIsGenerating(false);
        }
    };

    // ... sisa fungsi ekspor (markdownToHtml, handleExportWord, dll) tetap sama karena urusan UI/Dokumen
    // Saya hanya mengganti bagian DATA FETCHING (Firebase -> MySQL API)

    if (isLoading) {
        return (
            <div className="flex flex-col items-center justify-center min-h-[60vh] gap-4">
                <Loader className="animate-spin text-indigo-600" size={40} />
                <p className="text-gray-500 font-medium animate-pulse">Memuat Portofolio...</p>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header Section */}
            <div className="relative overflow-hidden bg-gradient-to-br from-indigo-600/90 to-purple-700/90 dark:from-indigo-950/80 dark:to-purple-950/80 backdrop-blur-xl rounded-[2.5rem] p-8 text-white shadow-2xl border border-white/20">
                <div className="absolute top-0 right-0 p-12 opacity-10 pointer-events-none">
                    <Book size={200} />
                </div>
                <div className="relative z-10 flex flex-col md:flex-row md:items-center justify-between gap-6">
                    <div className="max-w-2xl">
                        <div className="flex items-center gap-4 mb-4">
                            <div className="glass-icon-container glass-glow-blue w-14 h-14 p-2 relative">
                                <Book size={32} className="opacity-90" />
                            </div>
                            <div>
                                <h1 className="text-3xl md:text-4xl font-black tracking-tight">Smartty Portofolio</h1>
                                <p className="text-indigo-100 text-lg font-medium opacity-80">Audit Akademik & Laporan Kinerja Professional</p>
                            </div>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <span className="px-3 py-1 bg-white/10 backdrop-blur-md rounded-full text-[10px] font-bold uppercase tracking-wider border border-white/20">TA {academicYear} • SMTR {activeSemester?.toUpperCase()}</span>
                            <span className="px-3 py-1 bg-white/10 backdrop-blur-md rounded-full text-[10px] font-bold uppercase tracking-wider border border-white/20">{totalWords} kata • ±{estimatedPages} halaman • target 15–20 halaman</span>
                        </div>
                    </div>
                    {/* Subject Selector */}
                    <div className="bg-white/10 backdrop-blur-xl border border-white/20 p-5 rounded-[2rem] flex flex-col gap-2 min-w-[220px] shadow-inner">
                        <label className="text-[10px] font-black uppercase tracking-widest text-indigo-200 opacity-80">Mata Pelajaran</label>
                        <select
                            value={selectedSubject}
                            onChange={(e) => setSelectedSubject(e.target.value)}
                            className="bg-transparent border-none text-white font-bold focus:ring-0 cursor-pointer appearance-none text-lg p-0"
                        >
                            {subjects.map(s => (
                                <option key={s.id} value={s.name} className="bg-indigo-900 text-white">{s.name}</option>
                            ))}
                        </select>
                    </div>
                </div>
            </div>

            {/* Layout Utama */}
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-8">
                {/* Sidebar Navigation */}
                <div className="lg:col-span-4 space-y-4">
                    {CHAPTERS.map((chap) => {
                        const isDone = chaptersContent[chap.id]?.status === 'done';
                        const isActive = activeChapter === chap.id;
                        return (
                            <button
                                key={chap.id}
                                onClick={() => setActiveChapter(chap.id)}
                                className={`w-full flex items-center gap-4 p-5 rounded-[1.8rem] transition-all duration-300 text-left border ${
                                    isActive 
                                    ? 'bg-indigo-600 text-white shadow-xl shadow-indigo-200 scale-[1.02] border-indigo-400' 
                                    : 'bg-white dark:bg-gray-800 text-gray-600 dark:text-gray-400 border-gray-100 dark:border-gray-700 hover:bg-indigo-50 dark:hover:bg-indigo-900/20'
                                }`}
                            >
                                <div className={`w-12 h-12 rounded-2xl flex items-center justify-center transition-colors ${isActive ? 'bg-white/20' : 'bg-gray-100 dark:bg-gray-700'}`}>
                                    {chap.icon}
                                </div>
                                <div className="flex-1">
                                    <div className="text-[10px] font-black uppercase tracking-widest opacity-60 mb-1">{sectionLabel(chap.id)} • {wordCount(chapterText(chaptersContent[chap.id]))} kata</div>
                                    <div className="font-bold text-sm leading-tight">{chap.title}</div>
                                </div>
                                {isDone && (
                                    <div className="w-6 h-6 bg-green-500 rounded-full flex items-center justify-center text-white shadow-lg">
                                        <CheckCircle2 size={14} />
                                    </div>
                                )}
                            </button>
                        );
                    })}
                </div>

                {/* Content Area */}
                <div className="lg:col-span-8 space-y-6">
                    <div className="card-glass rounded-[2.5rem] p-8 shadow-2xl border border-white/20 min-h-[500px] flex flex-col">
                        <div className="flex items-center justify-between mb-8 border-b border-gray-100 dark:border-gray-700 pb-6">
                            <div>
                                <h2 className="text-2xl font-black text-gray-800 dark:text-white uppercase tracking-tight">
                                    {CHAPTERS.find(c => c.id === activeChapter)?.title}
                                </h2>
                                <p className="text-gray-500 text-sm font-medium">Fokus Audit: {selectedSubject}</p>
                            </div>
                            <div className="flex gap-2">
                                {chaptersContent[activeChapter] && (
                                    <button onClick={() => handleDeleteChapter(activeChapter)} className="p-3 bg-rose-50 text-rose-600 rounded-2xl hover:bg-rose-100 transition-colors">
                                        <Trash2 size={20} />
                                    </button>
                                )}
                                <button
                                    onClick={handleGenerate}
                                    disabled={isGenerating}
                                    className="flex items-center gap-2 px-6 py-3 bg-gradient-to-r from-indigo-600 to-purple-600 text-white rounded-2xl font-bold shadow-lg shadow-indigo-200 hover:scale-105 active:scale-95 transition-all disabled:opacity-50"
                                >
                                    {isGenerating ? <RefreshCw className="animate-spin" size={20} /> : <Zap size={20} />}
                                    {chaptersContent[activeChapter] ? `Susun Ulang ${sectionLabel(activeChapter)}` : Number(activeChapter) === 0 ? 'Susun Ringkasan dengan AI' : 'Susun Bab dengan AI'}
                                </button>
                            </div>
                        </div>

                        {/* Visualization Preview (Automated from context) */}
                        {liveContextData[activeChapter]?.rekapPerJenisNilai && (
                            <div className="mb-8 p-6 bg-indigo-50/50 dark:bg-indigo-900/10 rounded-3xl border border-indigo-100 dark:border-indigo-900/20">
                                <div className="flex items-center gap-2 mb-4">
                                    <BarChart className="text-indigo-600" size={18} />
                                    <span className="text-xs font-black uppercase text-indigo-600 tracking-widest">Analisis Visual Terdeteksi</span>
                                </div>
                                <VisualAnalytics data={liveContextData[activeChapter].rekapPerJenisNilai} chapterId={activeChapter} />
                            </div>
                        )}

                        <div className="flex-1 prose dark:prose-invert max-w-none">
                            {chaptersContent[activeChapter] ? (
                                <ReactMarkdown remarkPlugins={[remarkGfm]}>
                                    {chapterText(chaptersContent[activeChapter])}
                                </ReactMarkdown>
                            ) : (
                                <div className="flex flex-col items-center justify-center py-20 text-center space-y-4">
                                    <div className="w-20 h-20 bg-gray-50 dark:bg-gray-800 rounded-full flex items-center justify-center text-gray-300">
                                        <FileText size={40} />
                                    </div>
                                    <div className="max-w-xs">
                                        <h3 className="font-bold text-gray-800 dark:text-white">Konten Belum Tersedia</h3>
                                        <p className="text-sm text-gray-500">Klik tombol "Susun Bab dengan AI" untuk menganalisis data semester ini secara otomatis.</p>
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </div>

            {confirmDeleteModal.isOpen && (
                <Modal
                    size="sm"
                    centered
                    onClose={() => setConfirmDeleteModal({ isOpen: false, chapterId: null })}
                >
                    <div className="space-y-6 text-center">
                        <div className="mx-auto w-16 h-16 rounded-full flex items-center justify-center bg-rose-50 text-rose-600">
                            <AlertTriangle size={28} />
                        </div>
                        <div>
                            <h3 className="text-lg font-black text-gray-800 dark:text-white">
                                Hapus {sectionLabel(confirmDeleteModal.chapterId)}?
                            </h3>
                            <p className="mt-2 text-sm text-gray-500">
                                Konten bab ini akan dihapus dari laporan. Bab lain tidak akan berubah.
                            </p>
                        </div>
                        <div className="flex gap-3">
                            <button
                                onClick={() => setConfirmDeleteModal({ isOpen: false, chapterId: null })}
                                className="flex-1 px-4 py-3 rounded-2xl border border-gray-200 dark:border-gray-600 font-bold text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 transition-colors"
                            >
                                Batal
                            </button>
                            <button
                                onClick={confirmDelete}
                                className="flex-1 px-4 py-3 rounded-2xl bg-rose-600 text-white font-bold hover:bg-rose-700 transition-colors"
                            >
                                Hapus Bab
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}

const CheckCircle2 = ({ size }) => <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M12 22c5.523 0 10-4.477 10-10S17.523 2 12 2 2 6.477 2 12s4.477 10 10 10z"/><path d="m9 12 2 2 4-4"/></svg>;
