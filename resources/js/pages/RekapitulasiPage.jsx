import React, { useState, useEffect } from 'react';
import { useSearchParams } from 'react-router-dom';
import api from '../lib/axios';
import * as XLSX from 'xlsx';
import { saveAs } from 'file-saver';
import { asBlob } from 'html-docx-js-typescript';
import { Calendar, BookOpen, Award, AlertTriangle, Users, TrendingUp, FileDown, CheckCircle, XCircle, MapPin, RefreshCw, Loader2 } from 'lucide-react';
import toast from 'react-hot-toast';
import moment from 'moment';

import StyledInput from '../components/StyledInput';
import StyledSelect from '../components/StyledSelect';
import StyledButton from '../components/StyledButton';
import StyledTable from '../components/StyledTable';
import PieChart from '../components/PieChart';
import SummaryCard from '../components/SummaryCard';
import BarChart from '../components/BarChart';
import EmptyState from '../components/EmptyState';
import QuickDateFilter from '../components/QuickDateFilter';
import LoadingSpinner from '../components/LoadingSpinner';
import { generateJurnalRecapPDF, generateNilaiRecapPDF, generateViolationRecapPDF } from '../utils/pdfGenerator';
import { exportAttendanceMatrixExcel, exportAttendanceMatrixPDF } from '../utils/ExportAttendanceUtils';
import { getAllGrades, getAllAttendance, getAllInfractions } from '../utils/analysis';
import { useSettings } from '../utils/SettingsContext';
import { getAttitudePredicate } from '../utils/attitude';

const GRADE_TYPE_LABELS = {
  formatif: 'Formatif',
  sumatif: 'Sumatif',
  harian: 'Harian',
  ulangan: 'Ulangan',
  'ulangan harian': 'Ulangan Harian',
  uts: 'UTS',
  uas: 'UAS',
  'tengah semester': 'Tengah Semester',
  'akhir semester': 'Akhir Semester',
  praktik: 'Praktik',
  keterampilan: 'Keterampilan',
  tugas: 'Tugas',
  sikap: 'Sikap'
};

const GRADE_GROUPS = {
  harian: { key: 'harian', label: 'Harian', code: 'H', order: 0 },
  praktik: { key: 'praktik', label: 'Praktik', code: 'P', order: 1 },
  sumatif: { key: 'sumatif', label: 'Sumatif', code: 'S', order: 2 },
  sikap: { key: 'sikap', label: 'Sikap', code: 'K', order: 3 }
};

const getGradeTypeLabel = (type) => {
  const key = String(type || '').trim().toLowerCase();
  return GRADE_TYPE_LABELS[key] || String(type || '-');
};

// Fallback ke 'harian' mengikuti GradeCalculationService: semua jenis selain
// praktik/sikap masuk komponen pengetahuan, termasuk jenis lama/import.
const getGradeGroupKey = (type) => {
  const key = String(type || '').trim().toLowerCase();
  if (['formatif', 'harian', 'ulangan', 'ulangan harian', 'tugas'].includes(key)) return 'harian';
  if (['praktik', 'keterampilan'].includes(key)) return 'praktik';
  if (['sumatif', 'uts', 'uas', 'tengah semester', 'akhir semester'].includes(key)) return 'sumatif';
  if (key === 'sikap') return 'sikap';
  return 'harian';
};

const getGradeGroup = (type) => GRADE_GROUPS[getGradeGroupKey(type)] || GRADE_GROUPS.harian;

// Satu kolom mewakili satu penilaian (jenis + materi + tanggal), bukan satu record nilai siswa.
const getGradeTopicKey = (topic) => String(topic || '').trim().toLowerCase();

const getGradeItemKey = (record, type) => {
  const topicKey = getGradeTopicKey(record.topic) || '__tanpa_keterangan';
  const typeKey = String(type || '').trim().toLowerCase() || '-';
  const dateKey = record.date ? String(record.date).slice(0, 10) : '';
  return `${typeKey}|${topicKey}|${dateKey}`;
};

const formatGradeValue = (value) => String(Math.round(Number(value ?? 0)));

const formatGradeOrDash = (value) => (value === null || value === undefined || value === '' ? '-' : formatGradeValue(value));

const getNilaiItemLegend = (item) => {
  const date = item.date ? ` - ${moment(item.date).format('DD/MM/YYYY')}` : '';
  const groupLabel = item.groupLabel || getGradeGroup(item.type).label;
  return `${item.code}. [${groupLabel}] ${item.topic} (${getGradeTypeLabel(item.type)})${date}`;
};

const RekapitulasiPage = () => {
  const { activeSemester, academicYear } = useSettings();
  const [searchParams] = useSearchParams();
  const [activeTab, setActiveTab] = useState('kehadiran');
  const [dailyTab, setDailyTab] = useState('rangkuman'); // 'rangkuman' or 'harian'

  // General State
  const [classes, setClasses] = useState([]);
  const [subjects, setSubjects] = useState([]);
  const [assignments, setAssignments] = useState([]);
  const [userProfile, setUserProfile] = useState(null);
  const [schoolName, setSchoolName] = useState('');
  const [teacherName, setTeacherName] = useState('');

  // Loading States
  const [isLoadingAttendance, setIsLoadingAttendance] = useState(false);
  const [isLoadingJurnal, setIsLoadingJurnal] = useState(false);
  const [isLoadingNilai, setIsLoadingNilai] = useState(false);
  const [isLoadingViolation, setIsLoadingViolation] = useState(false);

  // Kehadiran State
  const [students, setStudents] = useState([]);
  const [selectedClass, setSelectedClass] = useState('');
  const [selectedSubject, setSelectedSubject] = useState('');
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');
  const [attendanceData, setAttendanceData] = useState([]);
  const [attendanceDates, setAttendanceDates] = useState([]); // New state for detailed report
  const [chartData, setChartData] = useState({ Hadir: 0, Sakit: 0, Izin: 0, Alpha: 0 });
  const [numDays, setNumDays] = useState(0);
  const [dailyAttendanceData, setDailyAttendanceData] = useState([]);
  const [rawAttendanceLogs, setRawAttendanceLogs] = useState([]);

  // Jurnal State
  const [jurnalStartDate, setJurnalStartDate] = useState('');
  const [jurnalEndDate, setJurnalEndDate] = useState('');
  const [selectedJurnalClass, setSelectedJurnalClass] = useState('');
  const [selectedJurnalSubject, setSelectedJurnalSubject] = useState('');
  const [jurnalData, setJurnalData] = useState([]);
  const [jurnalSearchTerm, setJurnalSearchTerm] = useState('');

  // Nilai State
  const [nilaiStartDate, setNilaiStartDate] = useState('');
  const [nilaiEndDate, setNilaiEndDate] = useState('');
  const [selectedNilaiClass, setSelectedNilaiClass] = useState('');
  const [selectedNilaiSubject, setSelectedNilaiSubject] = useState('');
  const [nilaiData, setNilaiData] = useState([]);
  const [nilaiItems, setNilaiItems] = useState([]);
  // Ambang kelulusan (KKM/KKTP) untuk kartu Kelulusan & warna NA.
  const [nilaiKkm, setNilaiKkm] = useState(75);

  // Pelanggaran State
  const [violationStartDate, setViolationStartDate] = useState('');
  const [violationEndDate, setViolationEndDate] = useState('');
  const [selectedViolationClass, setSelectedViolationClass] = useState('');
  const [violationData, setViolationData] = useState([]);

  // Signing Location State
  const [signingLocation, setSigningLocation] = useState('Jakarta');
  const [isDetectingLocation, setIsDetectingLocation] = useState(false);

  // Drill-down dari Monitoring Nilai: /rekapitulasi?classId=..&subjectId=..
  useEffect(() => {
    const classId = searchParams.get('classId');
    if (!classId) return;

    setActiveTab('nilai');
    setSelectedNilaiClass(classId);

    const subjectId = searchParams.get('subjectId');
    if (subjectId) setSelectedNilaiSubject(subjectId);
  }, [searchParams]);



  useEffect(() => {
    const fetchInitialData = async () => {
      try {
        const [profileRes, classesRes, subjectsRes] = await Promise.all([
          api.get('/profile'),
          api.get('/classes?all=true'),
          api.get('/subjects'),
        ]);

        const { profile, user } = profileRes.data;
        setUserProfile({ ...profile, ...user });
        setSchoolName(profile.school_name || '');
        setTeacherName(user.name || '');

        // /assignments is admin-only; teachers don't need it (teacher name falls back to profile).
        if (user?.role === 'admin' || user?.role === 'adminer') {
          try {
            const assignmentsRes = await api.get('/assignments');
            const assignmentData = assignmentsRes.data.data || assignmentsRes.data || [];
            setAssignments(assignmentData);
          } catch (e) {
            // Non-blocking: PDF export falls back to logged-in user name.
          }
        }

        // Try to set signing location from profile heuristic if not in localStorage
        const savedLoc = localStorage.getItem('QUIZ_SIGNING_LOCATION');
        if (savedLoc) {
          setSigningLocation(savedLoc);
        } else if (profile.school_name) {
          const school = profile.school_name;
          const parts = school.trim().split(' ');
          const last = parts[parts.length - 1];
          if (last.length > 2 && isNaN(last)) {
            setSigningLocation(last);
            localStorage.setItem('QUIZ_SIGNING_LOCATION', last);
          }
        }

        const classData = classesRes.data.data || classesRes.data || [];
        const fetchedClasses = [...classData].sort((a, b) => (a.rombel || '').localeCompare(b.rombel || ''));
        setClasses(fetchedClasses);

        const subjectData = subjectsRes.data.data || subjectsRes.data || [];
        const fetchedSubjects = [...subjectData].sort((a, b) => (a.name || '').localeCompare(b.name || ''));
        setSubjects(fetchedSubjects);
      } catch (error) {
        console.error("Error fetching initial data:", error);
      }
    };
    fetchInitialData();
  }, []);

  const handleDetectLocation = async () => {
    if (!navigator.geolocation) {
      toast.error("Browser tidak mendukung geolokasi.");
      return;
    }

    setIsDetectingLocation(true);
    navigator.geolocation.getCurrentPosition(
      async (position) => {
        try {
          const { latitude, longitude } = position.coords;
          const response = await fetch(`https://nominatim.openstreetmap.org/reverse?format=json&lat=${latitude}&lon=${longitude}`);
          const data = await response.json();

          const city = data.address.city || data.address.town || data.address.regency || data.address.county || 'Jakarta';
          const cleanCity = city.replace(/^(Kabupaten|Kota|Kab\.|Kota\s)\s+/i, '');
          setSigningLocation(cleanCity);
          localStorage.setItem('QUIZ_SIGNING_LOCATION', cleanCity);
          toast.success(`Lokasi terdeteksi: ${cleanCity}`);
        } catch (error) {
          console.error("Error detecting location:", error);
          toast.error("Gagal mendeteksi nama kota.");
        } finally {
          setIsDetectingLocation(false);
        }
      },
      (error) => {
        console.error("Geolocation error:", error);
        toast.error("Gagal mendapatkan lokasi.");
        setIsDetectingLocation(false);
      }
    );
  };

  useEffect(() => {
    const fetchStudents = async () => {
      const classToFetchId = selectedClass || selectedViolationClass;
      if (classToFetchId) {
        try {
          const res = await api.get('/students', {
            params: { class_id: classToFetchId }
          });
          const studentData = res.data.data || res.data || [];
          setStudents([...studentData].sort((a, b) => (a.name || '').localeCompare(b.name || '')));
        } catch (error) {
          console.error("Error fetching students:", error);
        }
      } else {
        setStudents([]);
      }
    };
    fetchStudents();
  }, [selectedClass, selectedViolationClass, classes]);

  const handleApplyFilter = async () => {
    if (!startDate || !endDate || !selectedClass) {
      alert('Silakan pilih rentang tanggal dan kelas.');
      return;
    }
    setIsLoadingAttendance(true);
    try {
      const start = new Date(startDate);
      const end = new Date(endDate);
      const timeDiff = end.getTime() - start.getTime();
      const dayDiff = Math.ceil(timeDiff / (1000 * 3600 * 24)) + 1;
      setNumDays(dayDiff);

      const response = await api.get('/attendances', {
        params: {
          class_id: selectedClass,
          subject_id: selectedSubject || undefined,
          date_start: startDate,
          date_end: endDate
        }
      });

      // Fetch matching students for the selected class to ensure synchronization
      const studentsRes = await api.get('/students', {
        params: { class_id: selectedClass }
      });
      const currentStudents = studentsRes.data.data || studentsRes.data || [];
      const sortedStudents = [...currentStudents].sort((a, b) => (a.name || '').localeCompare(b.name || ''));
      setStudents(sortedStudents);

      let attendanceList = response.data.data || response.data || [];
      if (!Array.isArray(attendanceList)) {
        attendanceList = [];
      }
      
      const rawDocs = attendanceList.map(item => ({
        ...item,
        studentId: item.student_id,
        status: (item.status || '').charAt(0).toUpperCase() + (item.status || '').slice(1) // Map 'hadir' to 'Hadir'
      }));

      let summary = {};
      sortedStudents.forEach(student => {
        summary[student.id] = { absen: student.absen, nis: student.nisn || student.nis, name: student.name, gender: student.gender, Hadir: 0, Sakit: 0, Izin: 0, Alpha: 0 };
      });

      let finalRawDocs = [];
      
      if (!selectedSubject) {
        // Kehadiran Harian Siswa (Mengambil Sesi 1 / Paling Awal)
        const dailyMap = {};
        rawDocs.forEach(record => {
          if (!dailyMap[record.date]) dailyMap[record.date] = { students: {} };
          if (!dailyMap[record.date].students[record.studentId]) {
            dailyMap[record.date].students[record.studentId] = [];
          }
          dailyMap[record.date].students[record.studentId].push(record);
        });

        Object.values(dailyMap).forEach(day => {
          Object.entries(day.students).forEach(([studentId, records]) => {
            if (summary[studentId]) {
              const sortedSessions = records.sort((a, b) => a.id - b.id);
              const firstRecord = sortedSessions[0];
              const statusMap = { 'Hadir': 'Hadir', 'Sakit': 'Sakit', 'Izin': 'Izin', 'Alpa': 'Alpha' };
              const mappedStatus = statusMap[firstRecord.status] || firstRecord.status;
              
              if (summary[studentId][mappedStatus] !== undefined) {
                summary[studentId][mappedStatus]++;
              }
              // Simpan status harian berdasarkan sesi pertama
              summary[studentId][firstRecord.date] = mappedStatus;
              finalRawDocs.push({...firstRecord, status: mappedStatus});
            }
          });
        });

      } else {
        // Mapel Spesifik (Menjumlahkan semua sesi dari mata pelajaran tersebut)
        rawDocs.forEach(record => {
          if (summary[record.studentId] && record.status) {
            const statusMap = { 'Hadir': 'Hadir', 'Sakit': 'Sakit', 'Izin': 'Izin', 'Alpa': 'Alpha' };
            const mappedStatus = statusMap[record.status] || record.status;
            if (summary[record.studentId][mappedStatus] !== undefined) {
              summary[record.studentId][mappedStatus]++;
            }
            // Store daily status for detailed report
            summary[record.studentId][record.date] = mappedStatus;
            finalRawDocs.push({...record, status: mappedStatus});
          }
        });
      }

      const uniqueDates = Array.from(new Set(finalRawDocs.map(doc => doc.date))).sort();
      const realSchoolDays = uniqueDates.length > 0 ? uniqueDates.length : dayDiff;
      setNumDays(realSchoolDays);
      setAttendanceDates(uniqueDates); 
      setRawAttendanceLogs(finalRawDocs);

      const tableData = Object.values(summary);
      const totalSummary = tableData.reduce((acc, curr) => {
        acc.Hadir += curr.Hadir;
        acc.Sakit += curr.Sakit;
        acc.Izin += curr.Izin;
        acc.Alpha += curr.Alpha;
        return acc;
      }, { Hadir: 0, Sakit: 0, Izin: 0, Alpha: 0 });

      // Calculate attendance percentage
      const totalRecords = totalSummary.Hadir + totalSummary.Sakit + totalSummary.Izin + totalSummary.Alpha;
      const attendancePercentage = totalRecords > 0 
        ? ((totalSummary.Hadir / totalRecords) * 100).toFixed(1) 
        : 0;

      setAttendanceData(tableData);
      setChartData({
        ...totalSummary,
        schoolDays: realSchoolDays,
        studentCount: sortedStudents.length,
        attendancePercentage: attendancePercentage,
        totalPossibleAttendance: totalRecords
      });

      // Process daily attendance data
      const dailyDataMap = {};
      rawDocs.forEach(record => {
        if (!dailyDataMap[record.date]) {
          dailyDataMap[record.date] = {
            date: record.date,
            hadir: 0,
            sakit: 0,
            izin: 0,
            alpha: 0,
            total: 0,
            students: [],
            className: classes.find(c => String(c.id) === String(selectedClass))?.name || '-'
          };
        }

        const student = sortedStudents.find(s => String(s.id) === String(record.studentId));
        if (student) {
          dailyDataMap[record.date].total++;
          const statusMap = { 'Hadir': 'hadir', 'Sakit': 'sakit', 'Izin': 'izin', 'Alpa': 'alpha' };
          const s = statusMap[record.status] || record.status.toLowerCase();
          if (dailyDataMap[record.date][s] !== undefined) dailyDataMap[record.date][s]++;

          dailyDataMap[record.date].students.push({
            name: student.name,
            absen: student.absen,
            status: record.status === 'Izin' ? 'Izin' : (record.status === 'Alpa' ? 'Alpha' : record.status)
          });
        }
      });

      // Calculate daily percentages
      Object.values(dailyDataMap).forEach(day => {
        const totalInClass = sortedStudents.length || day.total;
        day.percentage = ((day.hadir / totalInClass) * 100).toFixed(1);
      });

      // Convert to array and sort by date (newest first)
      const dailyDataArray = Object.values(dailyDataMap).sort((a, b) => new Date(b.date) - new Date(a.date));

      // Sort students by absen number within each day
      dailyDataArray.forEach(day => {
        day.students.sort((a, b) => (a.absen || 0) - (b.absen || 0));
      });

      setDailyAttendanceData(dailyDataArray);
    } catch (error) {
      console.error("Error fetching attendance:", error);
      alert("Gagal mengambil data kehadiran.");
    } finally {
      setIsLoadingAttendance(false);
    }
  };

  const handleKehadiranPDFExport = () => {
    if (attendanceData.length === 0) {
      alert('Tidak ada data kehadiran untuk diekspor ke PDF.');
      return;
    }
    const classObj = classes.find(c => String(c.id) === String(selectedClass));
    const subjectObj = subjects.find(s => String(s.id) === String(selectedSubject));
    const classLabel = classObj?.rombel || selectedClass;
    const finalLabel = selectedSubject && subjectObj ? `${classLabel} - Mapel: ${subjectObj.name}` : classLabel;

    // Cari guru yang mengajar mapel & kelas ini
    const selectedTeacherAssignment = assignments.find(a => 
      String(a.subject_id) === String(selectedSubject) && 
      String(a.class_id) === String(selectedClass)
    );

    const formatIndoDate = (dateStr) => {
      if (!dateStr) return '';
      const parts = dateStr.split('-');
      if (parts.length !== 3) return dateStr;
      const [year, month, day] = parts;
      const months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
      return `${parseInt(day)} ${months[parseInt(month) - 1]} ${year}`;
    };
    const periodLabel = `${formatIndoDate(startDate)} s.d. ${formatIndoDate(endDate)}`;

    exportAttendanceMatrixPDF(attendanceData, attendanceDates, {
      schoolName: schoolName,
      subjectName: selectedSubject && subjectObj ? subjectObj.name : '',
      academicYear: academicYear,
      className: classObj?.rombel || '',
      period: periodLabel,
      schoolPrincipalName: userProfile?.principalName || '',
      schoolPrincipalNip: userProfile?.principalNip || '',
      teacherName: subjectObj && selectedTeacherAssignment ? selectedTeacherAssignment.teacher?.name : (teacherName || userProfile?.name || ''),
      teacherNip: subjectObj && selectedTeacherAssignment ? (selectedTeacherAssignment.teacher?.nip || userProfile?.nip || '') : (userProfile?.nip || ''),
      fileName: `Rekapitulasi_Kehadiran_${finalLabel}_${startDate}_${endDate}.pdf`
    });
  };

  const handleKehadiranExcelExport = () => {
    if (attendanceData.length === 0) {
      alert('Tidak ada data kehadiran untuk diekspor ke Excel.');
      return;
    }
    const classObj = classes.find(c => String(c.id) === String(selectedClass));
    const subjectObj = subjects.find(s => String(s.id) === String(selectedSubject));
    const classLabel = classObj?.rombel || selectedClass;
    const finalLabel = selectedSubject && subjectObj ? `${classLabel}_${subjectObj.name}` : classLabel;
    
    const formatIndoDate = (dateStr) => {
      if (!dateStr) return '';
      const parts = dateStr.split('-');
      if (parts.length !== 3) return dateStr;
      const [year, month, day] = parts;
      const months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
      return `${parseInt(day)} ${months[parseInt(month) - 1]} ${year}`;
    };
    const periodLabel = `${formatIndoDate(startDate)} s.d. ${formatIndoDate(endDate)}`;

    exportAttendanceMatrixExcel(attendanceData, attendanceDates, {
      schoolName: schoolName,
      subjectName: selectedSubject && subjectObj ? subjectObj.name : '',
      academicYear: academicYear,
      className: classObj?.rombel || '',
      period: periodLabel,
      fileName: `Rekapitulasi_Kehadiran_${finalLabel}_${startDate}_${endDate}.xlsx`
    });
  };

  const handleKehadiranSesiExcelExport = () => {
    if (rawAttendanceLogs.length === 0) {
      alert('Tidak ada data kehadiran untuk diekspor.');
      return;
    }

    const classObj = classes.find(c => String(c.id) === String(selectedClass));
    
    // Sort raw logs by date and time
    const sortedLogs = [...rawAttendanceLogs].sort((a, b) => {
        if (a.date !== b.date) return a.date.localeCompare(b.date);
        return (a.time || '').localeCompare(b.time || '');
    });

    const worksheet = XLSX.utils.json_to_sheet(sortedLogs.map(item => ({
      'Tanggal': item.date || '',
      'Jam Sesi': item.time ? item.time.split(' - ')[0] : '',
      'Mata Pelajaran': item.subject || '',
      'NIS': item.student?.nis || '',
      'Nama Siswa': item.student?.name || 'Unknown',
      'Status': item.status || '',
      'Guru': item.teacher || '',
      'Sesi ID': item.id || '',
    })));

    const workbook = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(workbook, worksheet, 'Log Sesi');
    const excelBuffer = XLSX.write(workbook, { bookType: 'xlsx', type: 'array' });
    const data = new Blob([excelBuffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
    const subjectObj = subjects.find(s => String(s.id) === String(selectedSubject));
    const classLabel = classObj?.rombel || selectedClass;
    const finalLabel = selectedSubject && subjectObj ? `${classLabel}_${subjectObj.name}` : classLabel;

    saveAs(data, `Log_Sesi_Kehadiran_${finalLabel}_${startDate}_${endDate}.xlsx`);
  };

  const handleShowJurnal = async () => {
    if (!jurnalStartDate || !jurnalEndDate) {
      alert('Silakan pilih rentang tanggal.');
      return;
    }
    setIsLoadingJurnal(true);
    try {
      const response = await api.get('/journals', {
        params: {
          date_start: jurnalStartDate,
          date_end: jurnalEndDate,
          class_id: selectedJurnalClass || undefined,
          subject_id: selectedJurnalSubject || undefined,
        }
      });
      let journalList = response.data.data || response.data || [];
      if (!Array.isArray(journalList)) journalList = [];
      const fetchedJournals = journalList.map(item => ({
        ...item,
        className: item.class?.rombel || '',
        subjectName: item.subject?.name || '',
        classId: item.class_id,
        subjectId: item.subject_id,
        material: item.topic || '',
        learningObjectives: item.learning_objectives || '',
        learningActivities: item.learning_activities || '',
        reflection: item.reflection || '',
        followUp: item.follow_up || '',
        challenges: item.notes || '',
        teacherName: item.teacher?.name || '',
        isImplemented: item.status === 'Terlaksana',
        absentStudents: item.absentStudents || [],

        hadirCount: item.hadirCount || 0,
      })).sort((a, b) => new Date(b.date) - new Date(a.date));
      setJurnalData(fetchedJournals);
      console.log("DEBUG jurnal fetched:", fetchedJournals.length, "sample:", fetchedJournals[0]);
    } catch (error) {
      console.error("Error fetching journals:", error);
      alert("Gagal mengambil data jurnal.");
    } finally {
      setIsLoadingJurnal(false);
    }
  };

  const handleJurnalExport = () => {
    if (jurnalData.length === 0) {
      alert('Tidak ada data jurnal untuk diekspor ke PDF.');
      return;
    }
    const classObj = classes.find(c => String(c.id) === String(selectedJurnalClass));
    generateJurnalRecapPDF(jurnalData, jurnalStartDate, jurnalEndDate, teacherName, { ...userProfile, academicYear, activeSemester });
  };

  const handleJurnalWordExport = async () => {
    if (jurnalData.length === 0) {
      alert('Tidak ada data jurnal untuk diekspor ke Word.');
      return;
    }

    const fmtDateWord = (date) => {
      if (!date) return '-';
      return moment(date).locale('id').format('DD MMMM YYYY');
    };

    // Bangun HTML: kop + tabel (sama seperti export PDF), halaman A4 landscape
    let html = `<style>@page {size: A4 landscape; margin: 1cm; mso-page-orientation: landscape;}</style>
      <h2 style="text-align:center;margin-bottom:4px">JURNAL MENGAJAR</h2>
      <p style="text-align:center;margin-top:0">Periode tanggal: ${fmtDateWord(jurnalStartDate)} sampai tanggal: ${fmtDateWord(jurnalEndDate)}</p>
      <table border="1" cellpadding="4" cellspacing="0" style="border-collapse:collapse;width:100%">
      <thead><tr style="background:#f0f0f0">
        <th>Tanggal</th><th>Kelas</th><th>Mata Pelajaran</th><th>Materi</th>
        <th>Tujuan Pembelajaran</th><th>Kegiatan Pembelajaran</th><th>Refleksi</th>
        <th>Keterlaksanaan</th><th>Tindak Lanjut</th>
      </tr></thead><tbody>`;

    jurnalData.forEach(item => {
      // Format keterlaksanaan sama seperti export PDF
      let statusString = "Terlaksana";
      if (item.isImplemented === false) {
        statusString = `Tidak Terlaksana\nKet: ${item.challenges || '-'}`;
      }
      if (item.absentStudents && item.absentStudents.length > 0) {
        const sakitNames = item.absentStudents.filter(s => s.status === 'Sakit').map(s => s.name).join(', ');
        const izinNames = item.absentStudents.filter(s => s.status === 'Izin').map(s => s.name).join(', ');
        const alpaNames = item.absentStudents.filter(s => s.status === 'Alpa').map(s => s.name).join(', ');
        if (sakitNames) statusString += `\nSakit: ${sakitNames}`;
        if (izinNames) statusString += `\nIzin: ${izinNames}`;
        if (alpaNames) statusString += `\nAlpa: ${alpaNames}`;
      }
      const hadirLine = item.hadirCount != null ? `Peserta hadir: ${item.hadirCount}` : '';
      if (hadirLine) statusString += '\n' + hadirLine;
      const statusHtml = statusString.replace(/\n/g, '<br/>');

      html += `<tr>
        <td>${item.date || ''}</td>
        <td>${item.className || ''}</td>
        <td>${item.subjectName || ''}</td>
        <td>${item.material || ''}</td>
        <td>${item.learningObjectives || ''}</td>
        <td>${item.learningActivities || ''}</td>
        <td>${item.reflection || ''}</td>
        <td>${statusHtml}</td>
        <td>${item.followUp || ''}</td>
      </tr>`;
    });
    html += `</tbody></table>`;

    try {
      const converted = await asBlob(html);
      saveAs(converted, `Rekapitulasi_Jurnal_${jurnalStartDate}_${jurnalEndDate}.docx`);
    } catch (error) {
      console.error("Download Word error:", error);
      alert("Gagal membuat file Word.");
    }
  };

  const handleApplyNilaiFilter = async () => {
    if (!nilaiStartDate || !nilaiEndDate || !selectedNilaiClass || !selectedNilaiSubject) {
      alert('Silakan pilih rentang tanggal, kelas, dan mata pelajaran.');
      return;
    }
    setIsLoadingNilai(true);
    try {
      const [studentsRes, agreementRes, summaryRes] = await Promise.all([
        // Daftar siswa dari endpoint ini dibatasi role/penugasan, jadi hanya
        // dipakai sebagai tambahan. Sumber utama tetap ringkasan backend.
        api.get('/students', { params: { class_id: selectedNilaiClass } }).catch(() => ({ data: { data: [] } })),
        api.get(`/class-agreements/${selectedNilaiClass}`).catch(() => ({ data: { knowledge_weight: 40, practice_weight: 60, academic_weight: 50, attitude_weight: 50 } })),
        api.get('/grades/class-summary', {
          params: {
            class_id: selectedNilaiClass,
            subject_id: selectedNilaiSubject,
            semester: activeSemester,
            academic_year: academicYear,
            date_start: nilaiStartDate,
            date_end: nilaiEndDate
          }
        })
      ]);

      const fetchedStudentsRaw = studentsRes.data?.data || studentsRes.data || [];
      const fetchedStudents = Array.isArray(fetchedStudentsRaw) ? fetchedStudentsRaw : [];
      const summariesByStudent = summaryRes.data?.summaries || {};

      // Ringkasan backend memuat identitas siswa yang benar-benar punya nilai
      // pada kelas/periode ini (termasuk siswa yang sudah pindah rombel).
      const summaryStudents = Object.values(summariesByStudent)
        .map(s => s?.student)
        .filter(s => s && s.id);

      const mergedStudents = new Map();
      [...fetchedStudents, ...summaryStudents].forEach(st => {
        const key = String(st.id);
        mergedStudents.set(key, { ...(mergedStudents.get(key) || {}), ...st });
      });
      const recapStudents = Array.from(mergedStudents.values());

      // Satu request untuk seluruh kelas. Siswa tidak boleh hilang dari rekap
      // hanya karena ringkasannya kosong/gagal; baris tetap tampil dengan nilai 0.
      const summaries = recapStudents.map(st => ({
        student: st,
        summary: summariesByStudent[st.id] || summariesByStudent[String(st.id)] || null
      }));

      // Kumpulkan seluruh butir nilai pada mapel terpilih, dikelompokkan per penilaian.
      const itemsByKey = new Map();
      summaries.forEach(({ summary }) => {
        const subjectEntry = summary?.by_subject?.find(s => String(s.subject_id) === String(selectedNilaiSubject));
        subjectEntry?.by_type?.forEach(typeGroup => {
          typeGroup.records?.forEach(record => {
            const itemKey = getGradeItemKey(record, typeGroup.type);
            if (itemsByKey.has(itemKey)) return;
            itemsByKey.set(itemKey, {
              itemKey,
              topic: String(record.topic || '').trim() || 'Tanpa keterangan',
              type: typeGroup.type || '-',
              groupKey: getGradeGroupKey(typeGroup.type),
              groupLabel: getGradeGroup(typeGroup.type).label,
              date: record.date || null
            });
          });
        });
      });

      const groupCounters = {};
      const sortedItems = Array.from(itemsByKey.values())
        .sort((a, b) => {
          const groupA = GRADE_GROUPS[a.groupKey] || GRADE_GROUPS.harian;
          const groupB = GRADE_GROUPS[b.groupKey] || GRADE_GROUPS.harian;
          if (groupA.order !== groupB.order) return groupA.order - groupB.order;
          if (a.date && b.date && a.date !== b.date) return a.date.localeCompare(b.date);
          if (a.date && !b.date) return -1;
          if (!a.date && b.date) return 1;
          if (a.type !== b.type) return String(a.type).localeCompare(String(b.type));
          return a.topic.localeCompare(b.topic);
        })
        .map((item) => {
          const group = GRADE_GROUPS[item.groupKey] || GRADE_GROUPS.harian;
          groupCounters[group.key] = (groupCounters[group.key] || 0) + 1;
          const code = `${group.code}${String(groupCounters[group.key]).padStart(2, '0')}`;
          return { ...item, code, accessor: `item_${code}` };
        });

      const accessorByItem = new Map(sortedItems.map(item => [item.itemKey, item.accessor]));

      const finalNilaiData = summaries.map(({ student, summary }) => {
        const subjectEntry = summary?.by_subject?.find(s => String(s.subject_id) === String(selectedNilaiSubject));
        const nilaiAkhir = subjectEntry?.nilai_akhir ?? 0;
        const nilaiSikap = subjectEntry?.nilai_sikap ?? Math.max(0, 100 - (summary?.infraction_summary?.total_points || 0));

        // Rata-rata ringkasan dihitung per kelompok jenis, bukan dari
        // avg_knowledge yang menggabungkan seluruh jenis pengetahuan.
        const scoresByGroup = { harian: [], praktik: [], sumatif: [], sikap: [] };
        subjectEntry?.by_type?.forEach(typeGroup => {
          typeGroup.records?.forEach(record => {
            const groupKey = getGradeGroupKey(typeGroup.type);
            if (!scoresByGroup[groupKey]) scoresByGroup[groupKey] = [];
            scoresByGroup[groupKey].push(Number(record.score));
          });
        });
        const averageByGroup = (key) => {
          const values = scoresByGroup[key] || [];
          return values.length ? values.reduce((total, value) => total + value, 0) / values.length : null;
        };

        const itemScores = {};
        sortedItems.forEach(item => { itemScores[item.accessor] = '-'; });
        subjectEntry?.by_type?.forEach(typeGroup => {
          typeGroup.records?.forEach(record => {
            const itemKey = getGradeItemKey(record, typeGroup.type);
            const accessor = accessorByItem.get(itemKey);
            if (accessor && accessor in itemScores) itemScores[accessor] = formatGradeValue(record.score);
          });
        });

        return {
          absen: student.absen,
          nis: student.nisn || student.nis,
          name: student.name,
          ...itemScores,
          Harian_avg: formatGradeOrDash(averageByGroup('harian')),
          Sumatif_avg: formatGradeOrDash(averageByGroup('sumatif')),
          Praktik_avg: formatGradeOrDash(averageByGroup('praktik')),
          Sikap_avg: formatGradeValue(nilaiSikap),
          Sikap_predikat: getAttitudePredicate(Math.round(nilaiSikap)),
          NA: formatGradeValue(nilaiAkhir),
          knowledgeW: (agreementRes.data.knowledge_weight ?? 40).toString(),
          practiceW: (agreementRes.data.practice_weight ?? 60).toString(),
          akademikWeight: (agreementRes.data.academic_weight ?? 50).toString(),
          sikapWeight: (agreementRes.data.attitude_weight ?? 50).toString()
        };
      }).sort((a, b) => (Number(a.absen) || 0) - (Number(b.absen) || 0));

      setNilaiItems(sortedItems);
      setNilaiData(finalNilaiData);
    } catch (error) {
      console.error("Error fetching grades:", error);
      alert("Gagal mengambil data nilai.");
    } finally {
      setIsLoadingNilai(false);
    }
  };

  const handleNilaiPDFExport = () => {
    if (nilaiData.length === 0) {
      alert('Tidak ada data nilai untuk diekspor ke PDF.');
      return;
    }
    const classObj = classes.find(c => String(c.id) === String(selectedNilaiClass));
    const subjectObj = subjects.find(s => String(s.id) === String(selectedNilaiSubject));
    const nilaiLegend = nilaiItems.map(getNilaiItemLegend);
    generateNilaiRecapPDF(nilaiData, schoolName, nilaiStartDate, nilaiEndDate, teacherName, classObj?.rombel || selectedNilaiClass, subjectObj?.name || selectedNilaiSubject, userProfile, true, nilaiColumns, nilaiLegend);
  };

  const handleNilaiExcelExport = () => {
    if (nilaiData.length === 0) {
      alert('Tidak ada data nilai untuk diekspor ke Excel.');
      return;
    }
    const classObj = classes.find(c => String(c.id) === String(selectedNilaiClass));
    const subjectObj = subjects.find(s => String(s.id) === String(selectedNilaiSubject));
    const headerRow = nilaiColumns.map(col => col.header.label);
    const dataRows = nilaiData.map(row => nilaiColumns.map(col => row[col.accessor] ?? '-'));
    const worksheet = XLSX.utils.aoa_to_sheet([headerRow, ...dataRows]);
    if (nilaiItems.length > 0) {
      XLSX.utils.sheet_add_aoa(worksheet, [
        ['KETERANGAN KODE NILAI'],
        ...nilaiItems.map(item => [getNilaiItemLegend(item)])
      ], { origin: `A${dataRows.length + 3}` });
    }
    const workbook = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(workbook, worksheet, 'Nilai');
    const excelBuffer = XLSX.write(workbook, { bookType: 'xlsx', type: 'array' });
    const data = new Blob([excelBuffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
    saveAs(data, `Rekapitulasi_Nilai_${classObj?.rombel || selectedNilaiClass}_${subjectObj?.name || selectedNilaiSubject}_${nilaiStartDate}_${nilaiEndDate}.xlsx`);
  };

  const generateDeskripsi = (studentName, studentViolations, currentScore, nilaiSikap) => {
    if (studentViolations.length === 0) {
      return `Tidak ada catatan pelanggaran. Nilai Sikap: ${nilaiSikap} (Skor: ${currentScore})`;
    }

    const groupedViolations = studentViolations.reduce((acc, v) => {
      if (!acc[v.infractionType]) {
        acc[v.infractionType] = { count: 0, totalPoints: 0 };
      }
      acc[v.infractionType].count++;
      acc[v.infractionType].totalPoints += v.points;
      return acc;
    }, {});

    const violationDetails = Object.entries(groupedViolations).map(([type, data]) => {
      return `- ${type} (${data.count} kali, ${data.totalPoints} poin)`;
    }).join('\n');

    return `Memiliki catatan pelanggaran:\n${violationDetails}\nNilai Sikap: ${nilaiSikap} (Skor: ${currentScore})`;
  };

  const handleApplyViolationFilter = async () => {
    if (!violationStartDate || !violationEndDate || !selectedViolationClass) {
      alert('Silakan pilih rentang tanggal dan kelas.');
      return;
    }
    setIsLoadingViolation(true);
    try {
      const [studentsRes, violationsRes] = await Promise.all([
        api.get('/students', { params: { class_id: selectedViolationClass } }),
        api.get('/infractions', {
          params: {
            class_id: selectedViolationClass,
            subject_id: selectedSubject || undefined,
            date_start: violationStartDate,
            date_end: violationEndDate
          }
        })
      ]);

      const fetchedStudents = studentsRes.data.data || studentsRes.data || [];
      let violationList = violationsRes.data.data || violationsRes.data || [];
      if (!Array.isArray(violationList)) violationList = [];
      const rawViolations = violationList.map(v => ({
        ...v,
        studentId: v.student_id,
        infractionType: v.category || 'Lainnya'
      }));

      const studentViolationSummary = {};
      fetchedStudents.forEach(student => {
        studentViolationSummary[student.id] = {
          absen: student.absen,
          nis: student.nisn || student.nis,
          name: student.name,
          gender: student.gender,
          violationCount: 0,
          totalPointsDeducted: 0,
          violationsDetail: [],
          nilaiSikap: '',
          deskripsi: '',
        };
      });

      rawViolations.forEach(violation => {
        if (studentViolationSummary[violation.studentId]) {
          studentViolationSummary[violation.studentId].violationCount++;
          studentViolationSummary[violation.studentId].totalPointsDeducted += violation.points;
          studentViolationSummary[violation.studentId].violationsDetail.push(violation);
        }
      });

      const finalViolationData = Object.values(studentViolationSummary).map(studentData => {
        const currentScore = 100 - studentData.totalPointsDeducted;
        const nilaiSikap = getAttitudePredicate(currentScore);
        const deskripsi = generateDeskripsi(studentData.name, studentData.violationsDetail, currentScore, nilaiSikap);
        return {
          ...studentData,
          nilaiSikap,
          deskripsi,
        };
      }).sort((a, b) => a.absen - b.absen);

      setViolationData(finalViolationData);
    } catch (error) {
      console.error("Error fetching violations:", error);
      alert("Gagal mengambil data pelanggaran.");
    } finally {
      setIsLoadingViolation(false);
    }
  };

  const handleViolationPDFExport = () => {
    if (violationData.length === 0) {
      alert('Tidak ada data pelanggaran untuk diekspor ke PDF.');
      return;
    }
    const classObj = classes.find(c => String(c.id) === String(selectedViolationClass));
    generateViolationRecapPDF(violationData, schoolName, violationStartDate, violationEndDate, teacherName, classObj?.rombel || selectedViolationClass, userProfile);
  };

  const handleViolationExcelExport = () => {
    if (violationData.length === 0) {
      alert('Tidak ada data pelanggaran untuk diekspor ke Excel.');
      return;
    }
    const classObj = classes.find(c => String(c.id) === String(selectedViolationClass));
    const worksheet = XLSX.utils.json_to_sheet(violationData.map(item => ({
      'No. Absen': item.absen || '',
      'NISN': item.nis || '',
      'Nama Siswa': item.name || '',
      'Jenis Kelamin': item.gender || '',
      'Total Poin Pelanggaran': item.totalPointsDeducted || 0,
      'Nilai Sikap': item.nilaiSikap || '',
      'Deskripsi': item.deskripsi || '',
    })));
    const workbook = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(workbook, worksheet, 'Pelanggaran');
    const excelBuffer = XLSX.write(workbook, { bookType: 'xlsx', type: 'array' });
    const data = new Blob([excelBuffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
    saveAs(data, `Rekapitulasi_Pelanggaran_${classObj?.rombel || selectedViolationClass}_${violationStartDate}_${violationEndDate}.xlsx`);
  };



  const renderTabButton = (tabName, tabLabel, icon) => {
    const isActive = activeTab === tabName;
    return (
      <button
        className={`flex items-center gap-2 flex-shrink-0 py-2.5 px-4 text-sm font-semibold rounded-lg transition-all duration-300 ease-in-out focus:outline-none ${isActive ? 'bg-white dark:bg-surface-dark text-primary shadow-sm' : 'text-text-muted-light dark:text-text-muted-dark hover:bg-white/60 dark:hover:bg-surface-dark/60'}`}
        onClick={() => setActiveTab(tabName)}
      >
        {icon}
        {tabLabel}
      </button>
    );
  };

  const kehadiranColumns = [
    { header: { label: 'Nama Siswa' }, accessor: 'name' },
    { header: { label: 'Hadir' }, accessor: 'Hadir' },
    { header: { label: 'Sakit' }, accessor: 'Sakit' },
    { header: { label: 'Izin' }, accessor: 'Izin' },
    { header: { label: 'Alpha' }, accessor: 'Alpha' },
  ];

  const jurnalColumns = [
    { header: { label: 'Tanggal' }, accessor: 'date' },
    { header: { label: 'Kelas' }, accessor: 'className' },
    { header: { label: 'Mata Pelajaran' }, accessor: 'subjectName' },
    { header: { label: 'Materi' }, accessor: 'material' },
    { header: { label: 'Tujuan Pembelajaran' }, accessor: 'learningObjectives' },
    { header: { label: 'Kegiatan Pembelajaran' }, accessor: 'learningActivities' },
    { header: { label: 'Refleksi' }, accessor: 'reflection' },
    { header: { label: 'Hambatan' }, accessor: 'challenges' },
    { header: { label: 'Tindak Lanjut' }, accessor: 'followUp' },
    { header: { label: 'Keterlaksanaan' }, accessor: 'isImplemented' },
  ];

  const nilaiColumns = [
    { header: { label: 'No. Absen' }, accessor: 'absen' },
    { header: { label: 'NISN' }, accessor: 'nis' },
    { header: { label: 'Nama Siswa' }, accessor: 'name' },
    ...nilaiItems.map(item => ({ header: { label: item.code }, accessor: item.accessor })),
    { header: { label: 'Rata-rata Harian' }, accessor: 'Harian_avg' },
    { header: { label: 'Rata-rata Sumatif' }, accessor: 'Sumatif_avg' },
    {
      header: {
        label: nilaiData.length > 0 && nilaiData[0].practiceW
          ? `Praktik (${nilaiData[0].practiceW}%)`
          : 'Praktik'
      },
      accessor: 'Praktik_avg'
    },
    { header: { label: 'Nilai Akhir (NA)' }, accessor: 'NA' },
    {
      header: {
        label: nilaiData.length > 0 && nilaiData[0].sikapWeight
          ? `Sikap (${nilaiData[0].sikapWeight}%)`
          : 'Sikap'
      },
      accessor: 'Sikap_avg'
    },
    { header: { label: 'Predikat Sikap' }, accessor: 'Sikap_predikat' },
  ];

  const pelanggaranColumns = [
    { header: { label: 'No. Absen' }, accessor: 'absen' },
    { header: { label: 'NISN' }, accessor: 'nis' },
    { header: { label: 'Nama Siswa' }, accessor: 'name' },
    { header: { label: 'Jenis Kelamin' }, accessor: 'gender' },
    { header: { label: 'Total Poin Pelanggaran' }, accessor: 'totalPointsDeducted' },
    { header: { label: 'Nilai Sikap' }, accessor: 'nilaiSikap' },
    { header: { label: 'Deskripsi' }, accessor: 'deskripsi' },
  ];

  return (
    <div className="p-4 sm:p-6 min-h-screen bg-gray-50 dark:bg-gray-900 transition-colors duration-300">
      <div className="max-w-7xl mx-auto">
        <header className="flex flex-col md:flex-row md:items-center justify-between mb-8 gap-6">
          <div className="flex flex-col gap-2">
            <h1 className="text-3xl font-bold text-gray-900 dark:text-white flex items-center gap-3">
              <TrendingUp className="w-8 h-8 text-primary" />
              Rekapitulasi
            </h1>
            <div className="flex items-center gap-2 text-xs font-bold text-gray-500 dark:text-gray-400 bg-white dark:bg-surface-dark px-3 py-2 rounded-xl shadow-sm border border-gray-100 dark:border-gray-800 w-fit">
              <MapPin size={14} className="text-primary" />
              <span className="opacity-60 uppercase tracking-tighter">Lokasi TTD:</span>
              <input
                type="text"
                className="bg-transparent focus:outline-none min-w-[100px] text-gray-900 dark:text-gray-100"
                value={signingLocation}
                onChange={(e) => {
                  setSigningLocation(e.target.value);
                  localStorage.setItem('QUIZ_SIGNING_LOCATION', e.target.value);
                }}
                placeholder="Pilih Kota..."
              />
              <button
                onClick={handleDetectLocation}
                disabled={isDetectingLocation}
                className="hover:text-primary transition-colors disabled:opacity-50"
                title="Deteksi Lokasi GPS"
              >
                {isDetectingLocation ? <Loader2 size={14} className="animate-spin" /> : <RefreshCw size={14} />}
              </button>
            </div>
          </div>

          <div className="flex bg-white dark:bg-surface-dark p-1.5 rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 overflow-x-auto no-scrollbar">
            {renderTabButton('kehadiran', 'Kehadiran', <Users className="w-4 h-4" />)}
            {renderTabButton('jurnal', 'Jurnal', <BookOpen className="w-4 h-4" />)}
            {renderTabButton('nilai', 'Nilai', <Award className="w-4 h-4" />)}
            {renderTabButton('pelanggaran', 'Pelanggaran', <AlertTriangle className="w-4 h-4" />)}
          </div>
        </header>

        <main>
          {/* Tab Kehadiran */}
          {activeTab === 'kehadiran' && (
            <div className="space-y-6 animate-in fade-in slide-in-from-bottom-4 duration-500">
              <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-6">
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-end">
                  <div className="lg:col-span-8 flex flex-col md:flex-row gap-4">
                    <div className="flex-1">
                      <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Pilih Kelas</label>
                      <StyledSelect value={selectedClass} onChange={(e) => setSelectedClass(e.target.value)}>
                        <option value="">-- Pilih Kelas --</option>
                        {classes.map(c => <option key={c.id} value={c.id}>{c.rombel}</option>)}
                      </StyledSelect>
                    </div>
                    <div className="flex-1">
                      <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Mata Pelajaran</label>
                      <StyledSelect value={selectedSubject} onChange={(e) => setSelectedSubject(e.target.value)}>
                        <option value="">-- Kehadiran Harian Siswa --</option>
                        {subjects.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
                      </StyledSelect>
                    </div>
                    <div className="flex-1">
                      <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Rentang Tanggal</label>
                      <div className="flex items-center gap-2">
                        <StyledInput type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} />
                        <span className="text-gray-400">-</span>
                        <StyledInput type="date" value={endDate} onChange={(e) => setEndDate(e.target.value)} />
                      </div>
                    </div>
                  </div>
                  <div className="lg:col-span-4 flex flex-wrap gap-2 items-center justify-end">
                    <StyledButton onClick={handleApplyFilter} className="flex-1 min-w-[120px]">
                      Terapkan Filter
                    </StyledButton>
                    <div className="flex gap-2">
                      <StyledButton 
                        onClick={handleKehadiranPDFExport} 
                        disabled={attendanceData.length === 0}
                        className={`bg-red-50 text-red-600 hover:bg-red-100 dark:bg-red-900/20 dark:text-red-400 border-red-100 dark:border-red-900/30 ${attendanceData.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`}
                        title="Unduh PDF"
                      >
                        <FileDown className="w-5 h-5" /> PDF
                      </StyledButton>
                      <StyledButton 
                        onClick={handleKehadiranExcelExport} 
                        disabled={attendanceData.length === 0}
                        className={`bg-green-50 text-green-600 hover:bg-green-100 dark:bg-green-900/20 dark:text-green-400 border-green-100 dark:border-green-900/30 ${attendanceData.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`} 
                        title="Unduh Excel (Rangkuman)"
                      >
                        <FileDown className="w-5 h-5" /> Excel
                      </StyledButton>
                      <StyledButton 
                        onClick={handleKehadiranSesiExcelExport} 
                        disabled={rawAttendanceLogs.length === 0}
                        className={`bg-blue-50 text-blue-600 hover:bg-blue-100 dark:bg-blue-900/20 dark:text-blue-400 border-blue-100 dark:border-blue-900/30 ${rawAttendanceLogs.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`} 
                        title="Unduh Log Sesi Excel (Detail)"
                      >
                        <FileDown className="w-5 h-5" /> Sesi
                      </StyledButton>
                    </div>
                  </div>
                </div>
                <div className="mt-4">
                  <QuickDateFilter onSelect={(start, end) => { setStartDate(start); setEndDate(end); }} />
                </div>
              </div>

              {isLoadingAttendance ? (
                <div className="py-20"><LoadingSpinner label="Memuat data kehadiran..." /></div>
              ) : attendanceData.length > 0 ? (
                <>
                  <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                    <SummaryCard title="Hadir" value={chartData.Hadir} icon={<CheckCircle className="w-8 h-8 text-green-500" />} color="green" />
                    <SummaryCard title="Sakit" value={chartData.Sakit} icon={<TrendingUp className="w-8 h-8 text-blue-500" />} color="blue" />
                    <SummaryCard title="Izin" value={chartData.Izin} icon={<Calendar className="w-8 h-8 text-yellow-500" />} color="yellow" />
                    <SummaryCard title="Alpha" value={chartData.Alpha} icon={<AlertTriangle className="w-8 h-8 text-red-500" />} color="red" />
                    <SummaryCard 
                      title="Rata-rata Kehadiran" 
                      value={`${chartData.attendancePercentage}%`} 
                      icon={<TrendingUp className="w-8 h-8 text-primary" />} 
                      color="indigo" 
                      subtitle={`Dari ${chartData.totalPossibleAttendance} log`}
                    />
                  </div>

                  <div className="grid grid-cols-1 lg:grid-cols-3 gap-6 mt-6">
                    <div className="lg:col-span-1">
                      <PieChart data={chartData} />
                    </div>
                    <div className="lg:col-span-2 space-y-4">
                      {/* Sub-tabs untuk Rangkuman dan Harian */}
                      <div className="flex bg-gray-100 dark:bg-gray-800 p-1 rounded-lg w-fit">
                        <button
                          className={`py-2 px-4 rounded-md font-bold text-xs uppercase tracking-widest transition ${dailyTab === 'rangkuman'
                            ? 'bg-white dark:bg-surface-dark text-primary shadow-sm'
                            : 'text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200'
                            }`}
                          onClick={() => setDailyTab('rangkuman')}
                        >
                          Rangkuman Siswa
                        </button>
                        <button
                          className={`py-2 px-4 rounded-md font-bold text-xs uppercase tracking-widest transition ${dailyTab === 'harian'
                            ? 'bg-white dark:bg-surface-dark text-primary shadow-sm'
                            : 'text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200'
                            }`}
                          onClick={() => setDailyTab('harian')}
                        >
                          Rekap Harian
                        </button>
                      </div>

                      {dailyTab === 'rangkuman' ? (
                        <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 overflow-hidden">
                          <div className="p-6 border-b border-gray-100 dark:border-gray-800 flex justify-between items-center">
                            <h3 className="text-lg font-bold text-gray-900 dark:text-white">Rangkuman Kehadiran per Siswa</h3>
                            <span className="text-xs font-medium px-2 py-1 bg-primary/10 text-primary rounded-full">Total {numDays} Hari</span>
                          </div>
                          <div className="overflow-x-auto">
                            <StyledTable headers={kehadiranColumns.map(c => c.header)}>
                              {attendanceData.map((row, index) => (
                                <tr key={index} className="hover:bg-gray-50 dark:hover:bg-gray-800/50 transition-colors">
                                  {kehadiranColumns.map(col => (
                                    <td key={col.accessor} className="px-6 py-4 whitespace-nowrap text-sm text-gray-600 dark:text-gray-300 border-b border-gray-50 dark:border-gray-800">
                                      {col.accessor === 'name' ? (
                                        <div className="font-semibold text-gray-900 dark:text-white">{row[col.accessor]}</div>
                                      ) : (
                                        <span className={row[col.accessor] > 0 ? (col.accessor === 'Hadir' ? 'text-green-600 font-bold' : 'text-red-500 font-medium') : ''}>
                                          {row[col.accessor]}
                                        </span>
                                      )}
                                    </td>
                                  ))}
                                </tr>
                              ))}
                            </StyledTable>
                          </div>
                        </div>
                      ) : (
                        <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 overflow-hidden">
                          <div className="p-6 border-b border-gray-100 dark:border-gray-800">
                            <h3 className="text-lg font-bold text-gray-900 dark:text-white">Rekap Kehadiran per Tanggal</h3>
                            <p className="text-sm text-gray-500 dark:text-gray-400 mt-1">Melihat kehadiran siswa setiap hari pada periode yang dipilih</p>
                          </div>
                          <div className="overflow-x-auto max-h-[600px] overflow-y-auto p-6 space-y-4">
                            {dailyAttendanceData.length > 0 ? (
                               <>
                                {dailyAttendanceData.map((dayData, index) => (
                                  <div key={index} className="border border-gray-200 dark:border-gray-700 rounded-2xl overflow-hidden shadow-sm">
                                    <div className="bg-gray-50 dark:bg-gray-800 px-4 py-3 flex items-center justify-between">
                                      <div className="flex items-center gap-4">
                                        <div className="text-center bg-white dark:bg-surface-dark p-2 rounded-xl min-w-[60px] border border-gray-100 dark:border-gray-700">
                                          <div className="text-xs font-black text-primary">{dayData.percentage}%</div>
                                          <div className="text-[8px] font-bold text-gray-400 uppercase">Hadir</div>
                                        </div>
                                        <div>
                                          <h4 className="font-bold text-gray-900 dark:text-white">{moment(dayData.date).format('DD MMMM YYYY')}</h4>
                                          <p className="text-[10px] text-gray-500 dark:text-gray-400 font-bold uppercase tracking-tighter">
                                            Kelas: {dayData.className} • Total: {dayData.total} entry • Dari {students.length} siswa
                                          </p>
                                        </div>
                                      </div>
                                      <div className="flex gap-4 text-xs font-black">
                                        <span className="text-green-600">H: {dayData.hadir}</span>
                                        <span className="text-blue-600">S: {dayData.sakit}</span>
                                        <span className="text-yellow-600">I: {dayData.izin}</span>
                                        <span className="text-red-600">A: {dayData.alpha}</span>
                                      </div>
                                    </div>
                                    <div className="p-4 bg-white dark:bg-surface-dark">
                                      <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-2">
                                        {dayData.students.map((student, idx) => (
                                          <div
                                            key={idx}
                                            className={`px-3 py-2 rounded-xl border text-[11px] font-bold transition-all ${student.status === 'Hadir'
                                              ? 'bg-green-50/50 border-green-100 text-green-700 dark:bg-green-900/10 dark:border-green-900/20 dark:text-green-400'
                                              : student.status === 'Sakit'
                                                ? 'bg-blue-50/50 border-blue-100 text-blue-700 dark:bg-blue-900/10 dark:border-blue-900/20 dark:text-blue-400'
                                                : student.status === 'Izin'
                                                  ? 'bg-yellow-50/50 border-yellow-100 text-yellow-700 dark:bg-yellow-900/10 dark:border-yellow-900/20 dark:text-yellow-400'
                                                  : 'bg-red-50/50 border-red-100 text-red-700 dark:bg-red-900/10 dark:border-red-900/20 dark:text-red-400'
                                              }`}
                                          >
                                            <div className="flex justify-between items-center gap-2">
                                                <span className="truncate max-w-[80px]">{student.name}</span>
                                                <span className="opacity-70 text-[9px]">{student.status.charAt(0)}</span>
                                            </div>
                                          </div>
                                        ))}
                                      </div>
                                    </div>
                                  </div>
                                ))}
                               </>
                            ) : (
                              <div className="p-12 text-center text-gray-500 dark:text-gray-400">
                                Tidak ada data kehadiran harian.
                              </div>
                            )}
                          </div>
                        </div>
                      )}
                    </div>
                  </div>
                </>
              ) : (
                <EmptyState title="Belum ada data kehadiran" description="Silakan pilih kelas dan rentang tanggal lalu klik Terapkan Filter." icon={<Users className="w-16 h-16 text-gray-300" />} />
              )}
            </div>
          )}

          {/* Tab Jurnal */}
          {activeTab === 'jurnal' && (
            <div className="space-y-6 animate-in fade-in slide-in-from-bottom-4 duration-500">
              <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-6">
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6 items-end">
                  {/* Rentang Tanggal */}
                  <div className="flex flex-col">
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Rentang Tanggal</label>
                    <div className="grid grid-cols-2 gap-2">
                      <StyledInput type="date" value={jurnalStartDate} onChange={(e) => setJurnalStartDate(e.target.value)} className="w-full" />
                      <StyledInput type="date" value={jurnalEndDate} onChange={(e) => setJurnalEndDate(e.target.value)} className="w-full" />
                    </div>
                  </div>

                  {/* Mata Pelajaran */}
                  <div className="flex flex-col">
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Mata Pelajaran</label>
                    <StyledSelect value={selectedJurnalSubject} onChange={(e) => setSelectedJurnalSubject(e.target.value)} className="w-full">
                      <option value="">-- Semua Mapel --</option>
                      {subjects.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </StyledSelect>
                  </div>

                  {/* Kelas */}
                  <div className="flex flex-col">
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Kelas</label>
                    <StyledSelect value={selectedJurnalClass} onChange={(e) => setSelectedJurnalClass(e.target.value)} className="w-full">
                      <option value="">-- Semua Kelas --</option>
                      {classes.map(c => <option key={c.id} value={c.id}>{c.rombel}</option>)}
                    </StyledSelect>
                  </div>

                  {/* Cari Materi */}
                  <div className="flex flex-col">
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Cari Materi</label>
                    <StyledInput placeholder="Kata kunci..." value={jurnalSearchTerm} onChange={(e) => setJurnalSearchTerm(e.target.value)} className="w-full" />
                  </div>
                </div>

                {/* Buttons Row and Filters */}
                <div className="mt-6 flex flex-col sm:flex-row gap-3 justify-between border-t border-gray-100 dark:border-gray-800 pt-4 items-center">
                  <div className="w-full sm:w-auto">
                    <QuickDateFilter onSelect={(start, end) => { setJurnalStartDate(start); setJurnalEndDate(end); }} />
                  </div>

                  <div className="flex flex-wrap gap-2 w-full sm:w-auto justify-end items-center">
                    <StyledButton onClick={handleShowJurnal} className="px-6">
                      Tampilkan Data
                    </StyledButton>
                    <StyledButton 
                      onClick={handleJurnalExport} 
                      disabled={jurnalData.length === 0}
                      className={`bg-red-50 text-red-600 hover:bg-red-100 dark:bg-red-900/20 border-red-100 dark:border-red-900/30 gap-2 px-3 ${jurnalData.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`}
                    >
                      <FileDown className="w-4 h-4" /> PDF
                    </StyledButton>
                    <StyledButton 
                      onClick={handleJurnalWordExport} 
                      disabled={jurnalData.length === 0}
                      className={`bg-green-50 text-green-600 hover:bg-green-100 dark:bg-green-900/20 border-green-100 dark:border-green-900/30 gap-2 px-3 ${jurnalData.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`}
                    >
                      <FileDown className="w-4 h-4" /> Word
                    </StyledButton>
                  </div>
                </div>
              </div>

              {isLoadingJurnal ? (
                <div className="py-20"><LoadingSpinner label="Memuat jurnal mengajar..." /></div>
              ) : jurnalData.length > 0 ? (
                <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 overflow-hidden">
                  <div className="p-6 border-b border-gray-100 dark:border-gray-800">
                    <h3 className="text-lg font-bold text-gray-900 dark:text-white">Daftar Jurnal Mengajar</h3>
                  </div>
                  <div className="overflow-x-auto max-h-[600px] overflow-y-auto">
                    <StyledTable headers={jurnalColumns.map(c => c.header)}>
                      {jurnalData
                        .filter(item => {
                          const searchMatch = !jurnalSearchTerm ||
                            (item.material || '').toLowerCase().includes(jurnalSearchTerm.toLowerCase()) ||
                            (item.className || '').toLowerCase().includes(jurnalSearchTerm.toLowerCase()) ||
                            (item.subjectName || '').toLowerCase().includes(jurnalSearchTerm.toLowerCase());
                          const classMatch = !selectedJurnalClass || String(item.class_id) === String(selectedJurnalClass) || item.className === (classes.find(c => String(c.id) === String(selectedJurnalClass))?.rombel || '');
                          const subjectMatch = !selectedJurnalSubject || String(item.subject_id) === String(selectedJurnalSubject) || item.subjectName === (subjects.find(s => String(s.id) === String(selectedJurnalSubject))?.name || '');
                          return searchMatch && classMatch && subjectMatch;
                        })
                        .map((row) => (
                          <tr key={row.id} className="hover:bg-gray-50 dark:hover:bg-gray-800/50 transition-colors">
                            {jurnalColumns.map(col => (
                              <td key={col.accessor} className="px-6 py-4 whitespace-normal text-sm text-gray-600 dark:text-gray-300 border-b border-gray-50 dark:border-gray-800 min-w-[200px]">
                                {col.accessor === 'date' ? (
                                  <div className="font-medium whitespace-nowrap">{moment(row.date).format('DD/MM/YYYY')}</div>
                                ) : col.accessor === 'isImplemented' ? (
                                  <div className="min-w-[160px]">
                                    <span className={`inline-block px-2 py-1 rounded-full text-xs font-bold mb-1 ${row.isImplemented !== false ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700'}`}>
                                      {row.isImplemented !== false ? 'Terlaksana' : 'Tidak Terlaksana'}
                                    </span>
                                    {row.absentStudents && (
                                      <div className="text-xs text-gray-500 space-y-0.5 mt-1">
                                        <div>Peserta didik hadir: {row.hadirCount ?? 0}</div>
                                        {['Sakit', 'Izin', 'Alpa'].map(st => {
                                          const list = row.absentStudents.filter(s => s.status === st);
                                          const colorMap = {
                                            'Sakit': 'text-yellow-600',
                                            'Izin': 'text-blue-600',
                                            'Alpa': 'text-red-600',
                                          };
                                          return list.length > 0 ? (
                                            <div key={st}>
                                              <span className={`font-medium ${colorMap[st]}`}>{st}</span>
                                              : {list.map(s => s.name).join(', ')}
                                            </div>
                                          ) : null;
                                        })}
                                      </div>
                                    )}
                                  </div>
                                ) : (
                                  row[col.accessor] || '-'
                                )}
                              </td>
                            ))}
                          </tr>
                        ))}
                    </StyledTable>
                  </div>
                </div>
              ) : (
                <EmptyState title="Jurnal tidak ditemukan" description="Pilih rentang tanggal untuk melihat catatan jurnal mengajar Anda." icon={<BookOpen className="w-16 h-16 text-gray-300" />} />
              )}
            </div>
          )}

          {/* Tab Nilai */}
          {activeTab === 'nilai' && (
            <div className="space-y-6 animate-in fade-in slide-in-from-bottom-4 duration-500">
              <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-6">
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4 items-end">
                  <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Mata Pelajaran</label>
                    <StyledSelect value={selectedNilaiSubject} onChange={(e) => setSelectedNilaiSubject(e.target.value)}>
                      <option value="">-- Pilih Mapel --</option>
                      {subjects.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </StyledSelect>
                  </div>
                  <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Kelas</label>
                    <StyledSelect value={selectedNilaiClass} onChange={(e) => setSelectedNilaiClass(e.target.value)}>
                      <option value="">-- Pilih Kelas --</option>
                      {classes.map(c => <option key={c.id} value={c.id}>{c.rombel}</option>)}
                    </StyledSelect>
                  </div>
                  <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Mulai</label>
                    <StyledInput type="date" value={nilaiStartDate} onChange={(e) => setNilaiStartDate(e.target.value)} />
                  </div>
                  <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Akhir</label>
                    <StyledInput type="date" value={nilaiEndDate} onChange={(e) => setNilaiEndDate(e.target.value)} />
                  </div>
                  <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">KKM / KKTP</label>
                    <StyledInput
                      type="number"
                      min="0"
                      max="100"
                      value={nilaiKkm}
                      onChange={(e) => setNilaiKkm(Math.min(100, Math.max(0, parseInt(e.target.value, 10) || 0)))}
                    />
                  </div>
                </div>
                <div className="mt-6 flex flex-wrap gap-2 items-center">
                  <StyledButton onClick={handleApplyNilaiFilter} className="flex-1 min-w-[120px]">
                    Terapkan Filter
                  </StyledButton>
                  <StyledButton 
                    onClick={handleNilaiPDFExport} 
                    disabled={nilaiData.length === 0}
                    className={`bg-red-50 text-red-600 hover:bg-red-100 dark:bg-red-900/20 dark:text-red-400 border-red-100 dark:border-red-900/30 ${nilaiData.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`}
                    title="Unduh PDF"
                  >
                    <FileDown className="w-5 h-5" /> PDF
                  </StyledButton>
                  <StyledButton 
                    onClick={handleNilaiExcelExport} 
                    disabled={nilaiData.length === 0}
                    className={`bg-green-50 text-green-600 hover:bg-green-100 dark:bg-green-900/20 dark:text-green-400 border-green-100 dark:border-green-900/30 ${nilaiData.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`}
                    title="Unduh Excel"
                  >
                    <FileDown className="w-5 h-5" /> Excel
                  </StyledButton>
                </div>
                <div className="mt-4">
                  <QuickDateFilter onSelect={(start, end) => { setNilaiStartDate(start); setNilaiEndDate(end); }} />
                </div>
              </div>

              {isLoadingNilai ? (
                <div className="py-20"><LoadingSpinner label="Memproses data nilai..." /></div>
              ) : nilaiData.length > 0 ? (
                <>
                  <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <SummaryCard
                      title="Rata-rata Kelas"
                      value={Math.round(nilaiData.reduce((acc, curr) => acc + parseFloat(curr.NA), 0) / nilaiData.length)}
                      icon={<Award className="w-8 h-8 text-primary" />}
                      color="primary"
                    />
                    <SummaryCard
                      title="Nilai Tertinggi"
                      value={Math.max(...nilaiData.map(d => parseFloat(d.NA)))}
                      icon={<TrendingUp className="w-8 h-8 text-green-500" />}
                      color="green"
                    />
                    <SummaryCard
                      title="Nilai Terendah"
                      value={Math.min(...nilaiData.map(d => parseFloat(d.NA)))}
                      icon={<AlertTriangle className="w-8 h-8 text-red-500" />}
                      color="red"
                    />
                    <SummaryCard
                      title={`Kelulusan (NA ≥ ${nilaiKkm})`}
                      value={`${Math.round((nilaiData.filter(d => parseFloat(d.NA) >= nilaiKkm).length / nilaiData.length) * 100)}%`}
                      icon={<CheckCircle className="w-8 h-8 text-blue-500" />}
                      color="blue"
                    />
                  </div>

                  <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 overflow-hidden">
                    <div className="p-6 border-b border-gray-100 dark:border-gray-800 flex justify-between items-center">
                      <h3 className="text-lg font-bold text-gray-900 dark:text-white">Rekapitulasi Nilai Peserta Didik</h3>
                      <div className="text-sm font-medium text-primary bg-primary/10 px-3 py-1 rounded-full">
                        {subjects.find(s => String(s.id) === String(selectedNilaiSubject))?.name || selectedNilaiSubject}
                      </div>
                    </div>
                    <div className="overflow-x-auto">
                      <StyledTable headers={nilaiColumns.map(c => c.header)}>
                        {nilaiData.map((row, index) => (
                          <tr key={index} className="hover:bg-gray-50 dark:hover:bg-gray-800/50 transition-colors">
                            {nilaiColumns.map(col => (
                              <td key={col.accessor} className="px-6 py-4 whitespace-nowrap text-sm text-gray-600 dark:text-gray-300 border-b border-gray-50 dark:border-gray-800">
                                {col.accessor === 'name' ? (
                                  <div className="font-semibold text-gray-900 dark:text-white">{row[col.accessor]}</div>
                                ) : col.accessor === 'NA' ? (
                                  <span className={`font-bold ${parseFloat(row[col.accessor]) >= nilaiKkm ? 'text-green-600' : 'text-red-500'}`}>
                                    {row[col.accessor]}
                                  </span>
                                ) : (
                                  row[col.accessor]
                                )}
                              </td>
                            ))}
                          </tr>
                        ))}
                      </StyledTable>
                    </div>
                    {nilaiItems.length > 0 && (
                      <div className="p-6 border-t border-gray-100 dark:border-gray-800">
                        <h4 className="text-sm font-bold text-gray-900 dark:text-white mb-3">Keterangan Kode Nilai</h4>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-2">
                          {nilaiItems.map(item => (
                            <div key={item.itemKey} className="flex gap-2 text-xs text-gray-600 dark:text-gray-300">
                              <span className="font-mono font-bold text-primary">{item.code}.</span>
                              <span>[{item.groupLabel || getGradeGroup(item.type).label}] {item.topic} ({getGradeTypeLabel(item.type)}){item.date ? ` - ${moment(item.date).format('DD/MM/YYYY')}` : ''}</span>
                            </div>
                          ))}
                        </div>
                      </div>
                    )}
                  </div>
                </>
              ) : (
                <EmptyState title="Data nilai tidak tersedia" description="Pilih mata pelajaran, kelas, dan periode penilaian untuk melihat rekapitulasi." icon={<Award className="w-16 h-16 text-gray-300" />} />
              )}
            </div>
          )}

          {/* Tab Pelanggaran */}
          {activeTab === 'pelanggaran' && (
            <div className="space-y-6 animate-in fade-in slide-in-from-bottom-4 duration-500">
              <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-6">
                <div className="grid grid-cols-1 md:grid-cols-4 gap-6 items-end">
                  <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Pilih Kelas</label>
                    <StyledSelect value={selectedViolationClass} onChange={(e) => setSelectedViolationClass(e.target.value)}>
                      <option value="">-- Pilih Kelas --</option>
                      {classes.map(c => <option key={c.id} value={c.id}>{c.rombel}</option>)}
                    </StyledSelect>
                  </div>
                  <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Mata Pelajaran</label>
                    <StyledSelect value={selectedSubject} onChange={(e) => setSelectedSubject(e.target.value)}>
                      <option value="">-- Semua Mata Pelajaran --</option>
                      {subjects.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </StyledSelect>
                  </div>
                  <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1.5">Rentang Tanggal</label>
                    <div className="flex items-center gap-2">
                      <StyledInput type="date" value={violationStartDate} onChange={(e) => setViolationStartDate(e.target.value)} />
                      <span className="text-gray-400">-</span>
                      <StyledInput type="date" value={violationEndDate} onChange={(e) => setViolationEndDate(e.target.value)} />
                    </div>
                  </div>
                  <div className="flex flex-wrap gap-2 items-center md:justify-end">
                    <StyledButton onClick={handleApplyViolationFilter} className="flex-1 min-w-[120px]">
                      Filter
                    </StyledButton>
                    <div className="flex gap-2">
                      <StyledButton 
                        onClick={handleViolationPDFExport} 
                        disabled={violationData.length === 0}
                        className={`bg-red-50 text-red-600 hover:bg-red-100 dark:bg-red-900/20 dark:text-red-400 border-red-100 dark:border-red-900/30 ${violationData.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`}
                        title="Unduh PDF"
                      >
                        <FileDown className="w-5 h-5" /> PDF
                      </StyledButton>
                      <StyledButton 
                        onClick={handleViolationExcelExport} 
                        disabled={violationData.length === 0}
                        className={`bg-green-50 text-green-600 hover:bg-green-100 dark:bg-green-900/20 dark:text-green-400 border-green-100 dark:border-green-900/30 ${violationData.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}`}
                        title="Unduh Excel"
                      >
                        <FileDown className="w-5 h-5" /> Excel
                      </StyledButton>
                    </div>
                  </div>
                </div>
                <div className="mt-4">
                  <QuickDateFilter onSelect={(start, end) => { setViolationStartDate(start); setViolationEndDate(end); }} />
                </div>
              </div>

              {isLoadingViolation ? (
                <div className="py-20"><LoadingSpinner label="Menganalisis data kedisiplinan..." /></div>
              ) : violationData.length > 0 ? (
                <>
                  <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    <SummaryCard
                      title="Total Pelanggaran"
                      value={violationData.reduce((acc, curr) => acc + curr.violationCount, 0)}
                      icon={<AlertTriangle className="w-8 h-8 text-red-500" />}
                      color="red"
                    />
                    <SummaryCard
                      title="Siswa Terlibat"
                      value={violationData.filter(v => v.violationCount > 0).length}
                      icon={<Users className="w-8 h-8 text-orange-500" />}
                      color="orange"
                    />
                    <SummaryCard
                      title="Rata-rata Poin"
                      value={Math.round(violationData.reduce((acc, curr) => acc + curr.totalPointsDeducted, 0) / violationData.length)}
                      icon={<TrendingUp className="w-8 h-8 text-yellow-500" />}
                      color="yellow"
                    />
                  </div>

                  <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-6">
                    <h3 className="text-lg font-bold text-gray-900 dark:text-white mb-6">Analisis Statistik Pelanggaran</h3>
                    <div className="h-[300px]">
                      <BarChart
                        data={violationData
                          .filter(v => v.violationCount > 0)
                          .map(v => ({ label: v.name, value: v.violationCount }))
                          .sort((a, b) => b.value - a.value)
                          .slice(0, 10)
                        }
                      />
                    </div>
                  </div>

                  <div className="bg-white dark:bg-surface-dark rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 overflow-hidden">
                    <div className="p-6 border-b border-gray-100 dark:border-gray-800">
                      <h3 className="text-lg font-bold text-gray-900 dark:text-white">Detail Kedisiplinan Siswa</h3>
                    </div>
                    <div className="overflow-x-auto">
                      <StyledTable headers={pelanggaranColumns.map(c => c.header)}>
                        {violationData.map((row, index) => (
                          <tr key={index} className="hover:bg-gray-50 dark:hover:bg-gray-800/50 transition-colors">
                            {pelanggaranColumns.map(col => (
                              <td key={col.accessor} className="px-6 py-4 whitespace-normal text-sm text-gray-600 dark:text-gray-300 border-b border-gray-50 dark:border-gray-800 min-w-[150px]">
                                {col.accessor === 'name' ? (
                                  <div className="font-semibold text-gray-900 dark:text-white">{row[col.accessor]}</div>
                                ) : col.accessor === 'totalPointsDeducted' ? (
                                  <span className={`font-bold ${row[col.accessor] > 0 ? 'text-red-500' : 'text-green-600'}`}>
                                    -{row[col.accessor]}
                                  </span>
                                ) : col.accessor === 'nilaiSikap' ? (
                                  <span className={`px-2 py-1 rounded-full text-xs font-bold ${row.nilaiSikap === 'Sangat Baik' ? 'bg-green-100 text-green-700' :
                                    row.nilaiSikap === 'Baik' ? 'bg-blue-100 text-blue-700' :
                                      row.nilaiSikap === 'Cukup' ? 'bg-yellow-100 text-yellow-700' :
                                        'bg-red-100 text-red-700'
                                    }`}>
                                    {row.nilaiSikap}
                                  </span>
                                ) : (
                                  row[col.accessor]
                                )}
                              </td>
                            ))}
                          </tr>
                        ))}
                      </StyledTable>
                    </div>
                  </div>
                </>
              ) : (
                <EmptyState title="Data kedisiplinan kosong" description="Silakan pilih kelas dan periode untuk memantau kedisiplinan siswa." icon={<AlertTriangle className="w-16 h-16 text-gray-300" />} />
              )}
            </div>
          )}
        </main>
      </div>
    </div>
  );
};

export default RekapitulasiPage;
