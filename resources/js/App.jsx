import React, { useState, useEffect } from 'react';
import { Toaster } from 'react-hot-toast';
import { BrowserRouter as Router, Routes, Route, Navigate, useLocation } from 'react-router-dom';
import DashboardLayout from './components/DashboardLayout.jsx';
import StudentLayout from './components/StudentLayout.jsx';
import LoginPage from './pages/LoginPage.jsx';
import DashboardPage from './pages/DashboardPage.jsx';
import JadwalPage from './pages/JadwalPage.jsx';
import AbsensiPage from './pages/AbsensiPage.jsx';
import NilaiPage from './pages/NilaiPage.jsx';
import JurnalPage from './pages/JurnalPage.jsx';
import MasterDataPage from './pages/MasterDataPage.jsx';
import RekapitulasiPage from './pages/RekapitulasiPage.jsx';
import AboutPage from './pages/AboutPage.jsx';
import AsistenGuruPage from './pages/AsistenGuruPage.jsx';
import EarlyWarningPage from './pages/EarlyWarningPage.jsx';
import PelanggaranPage from './pages/PelanggaranPage.jsx';
import AnalisisKelasPage from './pages/AnalisisKelasPage.jsx';
import AnalisisUlanganHarianPage from './pages/AnalisisUlanganHarianPage.jsx';
import LeaderboardPage from './pages/LeaderboardPage.jsx';
import ProgramMengajarPage from './pages/ProgramMengajarPage.jsx';
import LessonPlanPage from './pages/LessonPlanPage.jsx';
import LkpdGeneratorPage from './pages/LkpdGeneratorPage.jsx';
import QuizGeneratorPage from './pages/QuizGeneratorPage.jsx';
import PenugasanPage from './pages/PenugasanPage.jsx';
import RekapIndividuPage from './pages/RekapIndividuPage.jsx';
import HandoutGeneratorPage from './pages/HandoutGeneratorPage.jsx';
import PortfolioPage from './pages/PortfolioPage.jsx';
import KartuKendaliPage from './pages/KartuKendaliPage.jsx';
import AssessmentKktpPage from './pages/PenilaianKktpPage.jsx';
import MonitoringAbsensiPage from './pages/MonitoringAbsensiPage.jsx';
import MonitoringNilaiPage from './pages/MonitoringNilaiPage.jsx';
import AbsensiTerlewatPage from './pages/AbsensiTerlewatPage.jsx';
import WaliKelasPage from './pages/WaliKelasPage.jsx';
import LibrarianLayout from './components/LibrarianLayout.jsx';
import LibraryDashboardPage from './pages/library/LibraryDashboardPage.jsx';
import BookCatalogPage from './pages/library/BookCatalogPage.jsx';
import LoanManagementPage from './pages/library/LoanManagementPage.jsx';
// Student (Parent) portal pages
import StudentDashboard from './pages/StudentDashboard.jsx';
import StudentAttendance from './pages/StudentAttendance.jsx';
import StudentGrades from './pages/StudentGrades.jsx';
import StudentTasks from './pages/StudentTasks.jsx';
import StudentInfractions from './pages/StudentInfractions.jsx';
import StudentLibraryPage from './pages/StudentLibraryPage.jsx';
import StudentSchedule from './pages/StudentSchedule.jsx';
import StudentParentReports from './pages/StudentParentReports.jsx';
import MonitoringLaporanOrtu from './pages/MonitoringLaporanOrtu.jsx';
import AppInstallationsPage from './pages/AppInstallationsPage.jsx';
import PengumumanPage from './pages/PengumumanPage.jsx';
import { ChatProvider } from './utils/ChatContext.jsx';
import { SettingsProvider } from './utils/SettingsContext.jsx';
import InstallPwaCard from './components/InstallPwaCard.jsx';
import WelcomeScreen from './components/WelcomeScreen.jsx';

import './index.css';

import api from './lib/axios';

function App() {
  const [user, setUser] = useState(null);
  const [isLoading, setIsLoading] = useState(true);
  const [isWelcomeVisible, setIsWelcomeVisible] = useState(true); // Always show for 3s (Branding)
  const [installPrompt, setInstallPrompt] = useState(null);
  const [showInstallCard, setShowInstallCard] = useState(false);
  const [isPwaInstalled, setIsPwaInstalled] = useState(false);

  // Check if PWA is already installed
  useEffect(() => {
    const checkPwaInstalled = () => {
      const isStandalone = window.matchMedia('(display-mode: standalone)').matches;
      setIsPwaInstalled(isStandalone);
    };
    checkPwaInstalled();
  }, []);

  // [PWA] Hide global shell splash when React is ready
  useEffect(() => {
    if (!isLoading) {
      const splash = document.getElementById('pwa-shell-splash');
      if (splash) splash.classList.add('hidden');
    }
  }, [isLoading]);

  useEffect(() => {
    const checkAuth = async () => {
      const token = localStorage.getItem('token');
      if (token) {
        try {
          const response = await api.get('/me');
          setUser(response.data);
        } catch (error) {
          localStorage.removeItem('token');
          setUser(null);
          setIsWelcomeVisible(true); // Show welcome screen if token is invalid/expired
        }
      } else {
        setUser(null);
      }
      setIsLoading(false);
    };

    checkAuth();

    // [PUSH NOTIFICATION] Register Service Worker for PWA (secure context only)
    const swPath = (window.Laravel?.basePath || '') + '/sw.js';
    const isSecure = window.isSecureContext; // true for localhost & HTTPS
    if ('serviceWorker' in navigator && 'PushManager' in window && isSecure) {
      navigator.serviceWorker.register(swPath)
        .then(registration => {
          console.log('Service Worker registered:', registration);
        })
        .catch(err => {
          console.error('Service Worker registration failed:', err);
        });
    }

    // Show welcome screen for 3s only if it's visible
    let timer;
    if (isWelcomeVisible) {
      timer = setTimeout(() => {
        setIsWelcomeVisible(false);
      }, 3000);
    }

    return () => {
      if (timer) clearTimeout(timer);
    };
  }, []);

  // [PUSH NOTIFICATION] Subscribe user when logged in as student/parent
  useEffect(() => {
    const subscribeToPush = async () => {
      try {
        const registration = await navigator.serviceWorker.ready;
        const urlBase64ToUint8Array = (base64String) => {
          const padding = '='.repeat((4 - base64String.length % 4) % 4);
          const base64 = (base64String + padding).replace(/\-/g, '+').replace(/_/g, '/');
          const rawData = window.atob(base64);
          const outputArray = new Uint8Array(rawData.length);
          for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
          }
          return outputArray;
        };

        const subscription = await registration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: urlBase64ToUint8Array('BHSZ1jnMryxWKqEKAaQmUDF5oM1FkMHM82vKa2Ab2Vwx4ahvBqgg_UmMurpXfQTFINV-aBJzS3Ya-g3gDQh5QvA')
        });
        
        await api.post('/save-push-subscription', { subscription });
        console.log('Push Subscription saved.');
      } catch (error) {
        console.error('Push Subscription failed:', error);
      }
    };

    if (user && ['student', 'parent'].includes(user.role) && window.isSecureContext) {
      subscribeToPush();
    }
  }, [user]);

  useEffect(() => {
    const handleBeforeInstallPrompt = (e) => {
      // Prevent the browser's default prompt
      e.preventDefault();

      // Store the event for later use
      setInstallPrompt(e);

      // Check if user already dismissed it this session using session storage
      const isDismissed = sessionStorage.getItem('pwa_dismissed') === 'true';
      if (!isDismissed) {
        setShowInstallCard(true);
      }
    };

    window.addEventListener('beforeinstallprompt', handleBeforeInstallPrompt);

    return () => {
      window.removeEventListener('beforeinstallprompt', handleBeforeInstallPrompt);
    };
  }, []);

  const handleInstall = () => {
    if (!installPrompt) {
      return;
    }
    installPrompt.prompt();
    installPrompt.userChoice.then((choiceResult) => {
      if (choiceResult.outcome === 'accepted') {
        console.log('User accepted the install prompt');
      }
      setShowInstallCard(false);
      setInstallPrompt(null);
    });
  };

  const handleDismiss = () => {
    setShowInstallCard(false);
    sessionStorage.setItem('pwa_dismissed', 'true');
  };

  // Only show the 3-second WelcomeScreen for branding at every session start
  if (isWelcomeVisible) {
    return (
      <div className="animate-welcome-fade-in">
        <WelcomeScreen />
      </div>
    );
  }

  // If we are still checking auth, show nothing (this lets the server-side Shell Splash 
  // from index.blade.php stay visible instead of flickering a white screen or login page)
  if (isLoading) {
    return null;
  }

  const basename = window.Laravel?.basePath || '/';
  
  const LayoutWrapper = () => {
    const location = useLocation();
    const isLibraryPath = location.pathname.startsWith('/library');

    if (user.role === 'parent') {
      return (
        <StudentLayout user={user} student={null} onLogout={() => setUser(null)}>
          <Routes>
            <Route path="/orangtua"           element={<StudentDashboard />} />
            <Route path="/orangtua/jadwal"    element={<StudentSchedule />} />
            <Route path="/orangtua/kehadiran" element={<StudentAttendance />} />
            <Route path="/orangtua/nilai"     element={<StudentGrades />} />
            <Route path="/orangtua/tugas"     element={<StudentTasks />} />
            <Route path="/orangtua/pelanggaran" element={<StudentInfractions />} />
            <Route path="/orangtua/perpustakaan" element={<StudentLibraryPage />} />
            <Route path="/orangtua/laporan" element={<StudentParentReports />} />
            <Route path="*"                element={<Navigate to="/orangtua" replace />} />
          </Routes>
        </StudentLayout>
      );
    }

    if (user.role === 'student') {
      return (
        <StudentLayout user={user} student={null} onLogout={() => setUser(null)}>
          <Routes>
            <Route path="/siswa"           element={<StudentDashboard />} />
            <Route path="/siswa/jadwal"    element={<StudentSchedule />} />
            <Route path="/siswa/kehadiran" element={<StudentAttendance />} />
            <Route path="/siswa/nilai"     element={<StudentGrades />} />
            <Route path="/siswa/tugas"     element={<StudentTasks />} />
            <Route path="/siswa/pelanggaran" element={<StudentInfractions />} />
            <Route path="/siswa/perpustakaan" element={<StudentLibraryPage />} />
            <Route path="/siswa/laporan" element={<StudentParentReports />} />
            <Route path="/orangtua"           element={<StudentDashboard />} />
            <Route path="/orangtua/jadwal"    element={<StudentSchedule />} />
            <Route path="/orangtua/kehadiran" element={<StudentAttendance />} />
            <Route path="/orangtua/nilai"     element={<StudentGrades />} />
            <Route path="/orangtua/tugas"     element={<StudentTasks />} />
            <Route path="/orangtua/pelanggaran" element={<StudentInfractions />} />
            <Route path="/orangtua/perpustakaan" element={<StudentLibraryPage />} />
            <Route path="/orangtua/laporan" element={<StudentParentReports />} />
            <Route path="*"                element={<Navigate to="/siswa" replace />} />
          </Routes>
        </StudentLayout>
      );
    }

    if (user?.role === 'librarian' && !isLibraryPath) {
      return <Navigate to="/library/dashboard" replace />;
    }

    if (isLibraryPath) {
      // Role protection: Only Admins and Librarians can access the library workspace
      if (!['admin', 'adminer', 'librarian'].includes(user?.role?.toLowerCase())) {
        return <Navigate to="/" replace />;
      }
      
      return (
        <LibrarianLayout user={user} onLogout={() => setUser(null)}>
          <Routes>
            <Route path="/library/dashboard" element={<LibraryDashboardPage />} />
            <Route path="/library/books" element={<BookCatalogPage />} />
            <Route path="/library/loans" element={<LoanManagementPage />} />
            <Route path="*" element={<Navigate to="/library/dashboard" replace />} />
          </Routes>
        </LibrarianLayout>
      );
    }

    return (
      <DashboardLayout user={user} onLogout={() => setUser(null)}>
        <Routes>
          <Route path="/" element={<DashboardPage />} />
          <Route path="/jadwal" element={<JadwalPage />} />
          <Route path="/absensi" element={<AbsensiPage />} />
          <Route path="/absensi-terlewat" element={<AbsensiTerlewatPage />} />
          <Route path="/nilai" element={<NilaiPage />} />
          <Route path="/jurnal" element={<JurnalPage />} />
          <Route path="/rekapitulasi" element={<RekapitulasiPage />} />
          <Route path="/rekap-individu" element={<RekapIndividuPage />} />
          <Route path="/master-data" element={<MasterDataPage />} />
          <Route path="/about" element={<AboutPage installPrompt={installPrompt} onInstall={handleInstall} isPwaInstalled={isPwaInstalled} />} />
          <Route path="/analisis-kelas" element={<AnalisisKelasPage />} />
          <Route path="/analisis-ulangan-harian" element={<AnalisisUlanganHarianPage />} />
          <Route path="/sistem-peringatan" element={<EarlyWarningPage />} />
          <Route path="/radar-perwalian" element={<EarlyWarningPage />} />
          <Route path="/asisten-guru" element={<AsistenGuruPage />} />
          <Route path="/analisis-rombel/:rombel" element={<AnalisisKelasPage />} />
          <Route path="/pelanggaran" element={<PelanggaranPage />} />
          <Route path="/leaderboard" element={<LeaderboardPage />} />
          <Route path="/program-mengajar" element={<ProgramMengajarPage />} />
          <Route path="/rpp" element={<LessonPlanPage />} />
          <Route path="/lkpd-generator" element={<LkpdGeneratorPage />} />
          <Route path="/handout-generator" element={<HandoutGeneratorPage />} />
          <Route path="/quiz-generator" element={<QuizGeneratorPage />} />
          <Route path="/penugasan" element={<PenugasanPage />} />
          <Route path="/penilaian-kktp" element={<AssessmentKktpPage />} />
          <Route path="/monitoring-absensi" element={<MonitoringAbsensiPage />} />
          <Route path="/monitoring-nilai" element={<MonitoringNilaiPage />} />
          <Route path="/wali-kelas" element={<WaliKelasPage />} />
          <Route path="/portfolio" element={<PortfolioPage />} />
          <Route path="/kartu-kendali" element={<KartuKendaliPage />} />
          <Route path="/monitoring-laporan-ortu" element={<MonitoringLaporanOrtu />} />
          <Route path="/instalasi-aplikasi" element={<AppInstallationsPage />} />
          <Route path="/pengumuman" element={<PengumumanPage />} />
          <Route path="*" element={<Navigate to="/" replace />} />
        </Routes>
      </DashboardLayout>
    );
  };

  return (
    <Router basename={basename}>
      <Toaster position="bottom-center" reverseOrder={false} />
      <SettingsProvider>
        <ChatProvider>
          <div className="min-h-screen bg-background-light dark:bg-background-dark font-sans transition-colors duration-200">
            {user ? (
              <LayoutWrapper />
            ) : (
              <Routes>
                <Route path="/login" element={<LoginPage />} />
                <Route path="*" element={<Navigate to="/login" replace />} />
              </Routes>
            )}
          </div>
        </ChatProvider>
      </SettingsProvider>
      {showInstallCard && (
        <InstallPwaCard
          role={user?.role}
          onInstall={handleInstall}
          onDismiss={handleDismiss}
        />
      )}
    </Router>
  );
}

export default App;
