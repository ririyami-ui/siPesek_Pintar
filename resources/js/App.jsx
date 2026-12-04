import React, { useState, useEffect, lazy, Suspense } from 'react';
import { Loader2 } from 'lucide-react';
import { Toaster } from 'react-hot-toast';
import { BrowserRouter as Router, Routes, Route, Navigate, useLocation } from 'react-router-dom';
import DashboardLayout from './components/DashboardLayout.jsx';
import StudentLayout from './components/StudentLayout.jsx';
import LibrarianLayout from './components/LibrarianLayout.jsx';
import LoginPage from './pages/LoginPage.jsx';
import { ChatProvider } from './utils/ChatContext.jsx';
import { SettingsProvider } from './utils/SettingsContext.jsx';
import InstallPwaCard from './components/InstallPwaCard.jsx';
import WelcomeScreen from './components/WelcomeScreen.jsx';

import './index.css';

// Halaman dimuat terpisah (lazy) agar bundle awal tidak membawa seluruh aplikasi.
const DashboardPage = lazy(() => import('./pages/DashboardPage.jsx'));
const JadwalPage = lazy(() => import('./pages/JadwalPage.jsx'));
const AbsensiPage = lazy(() => import('./pages/AbsensiPage.jsx'));
const NilaiPage = lazy(() => import('./pages/NilaiPage.jsx'));
const JurnalPage = lazy(() => import('./pages/JurnalPage.jsx'));
const MasterDataPage = lazy(() => import('./pages/MasterDataPage.jsx'));
const RekapitulasiPage = lazy(() => import('./pages/RekapitulasiPage.jsx'));
const AboutPage = lazy(() => import('./pages/AboutPage.jsx'));
const AsistenGuruPage = lazy(() => import('./pages/AsistenGuruPage.jsx'));
const EarlyWarningPage = lazy(() => import('./pages/EarlyWarningPage.jsx'));
const PelanggaranPage = lazy(() => import('./pages/PelanggaranPage.jsx'));
const AnalisisKelasPage = lazy(() => import('./pages/AnalisisKelasPage.jsx'));
const AnalisisUlanganHarianPage = lazy(() => import('./pages/AnalisisUlanganHarianPage.jsx'));
const LeaderboardPage = lazy(() => import('./pages/LeaderboardPage.jsx'));
const ProgramMengajarPage = lazy(() => import('./pages/ProgramMengajarPage.jsx'));
const LessonPlanPage = lazy(() => import('./pages/LessonPlanPage.jsx'));
const LkpdGeneratorPage = lazy(() => import('./pages/LkpdGeneratorPage.jsx'));
const QuizGeneratorPage = lazy(() => import('./pages/QuizGeneratorPage.jsx'));
const PenugasanPage = lazy(() => import('./pages/PenugasanPage.jsx'));
const RekapIndividuPage = lazy(() => import('./pages/RekapIndividuPage.jsx'));
const HandoutGeneratorPage = lazy(() => import('./pages/HandoutGeneratorPage.jsx'));
const PortfolioPage = lazy(() => import('./pages/PortfolioPage.jsx'));
const KartuKendaliPage = lazy(() => import('./pages/KartuKendaliPage.jsx'));
const AssessmentKktpPage = lazy(() => import('./pages/PenilaianKktpPage.jsx'));
const MonitoringAbsensiPage = lazy(() => import('./pages/MonitoringAbsensiPage.jsx'));
const MonitoringNilaiPage = lazy(() => import('./pages/MonitoringNilaiPage.jsx'));
const AbsensiTerlewatPage = lazy(() => import('./pages/AbsensiTerlewatPage.jsx'));
const WaliKelasPage = lazy(() => import('./pages/WaliKelasPage.jsx'));
const LibraryDashboardPage = lazy(() => import('./pages/library/LibraryDashboardPage.jsx'));
const BookCatalogPage = lazy(() => import('./pages/library/BookCatalogPage.jsx'));
const LoanManagementPage = lazy(() => import('./pages/library/LoanManagementPage.jsx'));
const StudentDashboard = lazy(() => import('./pages/StudentDashboard.jsx'));
const StudentAttendance = lazy(() => import('./pages/StudentAttendance.jsx'));
const StudentGrades = lazy(() => import('./pages/StudentGrades.jsx'));
const StudentTasks = lazy(() => import('./pages/StudentTasks.jsx'));
const StudentInfractions = lazy(() => import('./pages/StudentInfractions.jsx'));
const StudentLibraryPage = lazy(() => import('./pages/StudentLibraryPage.jsx'));
const StudentSchedule = lazy(() => import('./pages/StudentSchedule.jsx'));
const StudentParentReports = lazy(() => import('./pages/StudentParentReports.jsx'));
const MonitoringLaporanOrtu = lazy(() => import('./pages/MonitoringLaporanOrtu.jsx'));
const AppInstallationsPage = lazy(() => import('./pages/AppInstallationsPage.jsx'));
const PengumumanPage = lazy(() => import('./pages/PengumumanPage.jsx'));

const PageLoader = () => (
  <div className="flex items-center justify-center min-h-[300px]">
    <Loader2 className="animate-spin text-purple-600" size={32} />
  </div>
);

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
          <Suspense fallback={<PageLoader />}>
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
          </Suspense>
        </StudentLayout>
      );
    }

    if (user.role === 'student') {
      return (
        <StudentLayout user={user} student={null} onLogout={() => setUser(null)}>
          <Suspense fallback={<PageLoader />}>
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
          </Suspense>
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
          <Suspense fallback={<PageLoader />}>
          <Routes>
            <Route path="/library/dashboard" element={<LibraryDashboardPage />} />
            <Route path="/library/books" element={<BookCatalogPage />} />
            <Route path="/library/loans" element={<LoanManagementPage />} />
            <Route path="*" element={<Navigate to="/library/dashboard" replace />} />
          </Routes>
          </Suspense>
        </LibrarianLayout>
      );
    }

    return (
      <DashboardLayout user={user} onLogout={() => setUser(null)}>
        <Suspense fallback={<PageLoader />}>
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
        </Suspense>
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
