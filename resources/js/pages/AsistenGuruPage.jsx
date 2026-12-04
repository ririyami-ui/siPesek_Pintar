import React, { useState, useEffect, useLayoutEffect, useMemo, useRef } from 'react';
import { Send, Bot, User, Loader, Mic, MicOff, Image as ImageIcon, X, Trash2, Volume2, VolumeX, StopCircle, Sparkles } from 'lucide-react';
import ReactMarkdown from 'react-markdown';
import remarkMath from 'remark-math';
import rehypeKatex from 'rehype-katex';
import remarkGfm from 'remark-gfm';
import 'katex/dist/katex.min.css'; // Import KaTeX CSS
import { generateChatResponse } from '../utils/gemini';
import { getChatSuggestions } from '../utils/chatSuggestions';
import api from '../lib/axios';
import toast from 'react-hot-toast';
import { useChat } from '../utils/ChatContext.jsx';
import { useSettings } from '../utils/SettingsContext';
import '../components/TypingIndicator.css'; // Import the CSS for the typing indicator
import './MarkdownStyles.css'; // Import the CSS for markdown styles
import Modal from '../components/Modal';

const AsistenGuruPage = () => {
  const { geminiModel, activeSemester, academicYear, userProfile: settingsProfile } = useSettings();
  const { chatHistory, loadingHistory, addMessageToHistory, setChatHistory, clearChat } = useChat();
  const [input, setInput] = useState('');
  const [loading, setLoading] = useState(false);
  const [userProfile, setUserProfile] = useState(settingsProfile || null);
  const [isListening, setIsListening] = useState(false); // State for voice input
  const [selectedImage, setSelectedImage] = useState(null); // State for image upload
  const [confirmModal, setConfirmModal] = useState({ isOpen: false, title: '', message: '', onConfirm: null });

  const [liveContext, setLiveContext] = useState(null);
  const [fetchingContext, setFetchingContext] = useState(false);

  const chatContainerRef = useRef(null);
  const textareaRef = useRef(null);
  const recognitionRef = useRef(null); // Ref for SpeechRecognition instance
  const fileInputRef = useRef(null); // Ref for file input
  const pendingPromptRef = useRef(null); // Prompt dari URL ?prompt= yang belum dikirim
  const userTypedRef = useRef(false); // Menandai user sudah mengetik agar prompt URL tidak menimpa
  const promptSentRef = useRef(false); // Mencegah prompt URL terkirim dua kali
  const [isSpeaking, setIsSpeaking] = useState(false);
  const [autoSpeak, setAutoSpeak] = useState(true);

  const fetchLiveContext = async () => {
    setFetchingContext(true);
    try {
      // Fetch recent attendance, grades, journals, students via API
      const [attRes, gradesRes, journalsRes, studentsRes] = await Promise.all([
        api.get('/attendances', { params: { semester: activeSemester, academic_year: academicYear } }),
        api.get('/grades', { params: { semester: activeSemester, academic_year: academicYear } }),
        api.get('/journals', { params: { semester: activeSemester, academic_year: academicYear } }),
        api.get('/students')
      ]);

      // Handle both direct array and {data: []} structure
      const attendance = Array.isArray(attRes.data) ? attRes.data : (attRes.data?.data || []);
      const grades = Array.isArray(gradesRes.data) ? gradesRes.data : (gradesRes.data?.data || []);
      const journalsData = Array.isArray(journalsRes.data) ? journalsRes.data : (journalsRes.data?.data || []);
      const students = Array.isArray(studentsRes.data) ? studentsRes.data : (studentsRes.data?.data || []);
      const journals = journalsData.map(j => ({
        date: j.date,
        material: j.topic,
        challenges: j.challenges,
        reflection: j.reflection
      })).slice(-5); // Get last 5 journals

      // Summarize
      const stats = {
        semester: activeSemester,
        academicYear,
        totalStudents: students.length,
        avgAttendance: attendance.length > 0 ? (attendance.filter(a => a.status === 'hadir').length / attendance.length * 100).toFixed(1) : '?',
        attendanceBreakdown: {
          hadir: attendance.filter(a => a.status === 'hadir').length,
          sakit: attendance.filter(a => a.status === 'sakit').length,
          izin: attendance.filter(a => a.status === 'izin').length,
          alpa: attendance.filter(a => a.status === 'alpa').length
        },
        avgGrade: grades.length > 0 ? (grades.reduce((a, b) => a + parseFloat(b.score || 0), 0) / grades.length).toFixed(1) : '?',
        lowGradeCount: grades.filter(g => parseFloat(g.score || 0) < 65).length,
        recentMaterials: journals.map(j => j.material).filter(Boolean),
        recentChallenges: journals.filter(j => j.challenges).map(j => j.challenges),
        lastUpdate: new Date().toLocaleString('id-ID')
      };

      setLiveContext(stats);
      return stats;
    } catch (error) {
      console.error("Error fetching live context:", error);
      return null;
    } finally {
      setFetchingContext(false);
    }
  };

  // Enhanced text-to-speech pre-processing for mathematical notation
  const preprocessMathText = (text) => {
    let processed = text;
    // Remove Markdown boldness and italics
    processed = processed.replace(/\*\*([^*]+)\*\*/g, '$1');
    processed = processed.replace(/\*([^*]+)\*/g, '$1');
    // Remove Markdown headers (hash symbols)
    processed = processed.replace(/#+/g, '');
    // Basic LaTeX replacements
    processed = processed.replace(/\\\(/g, '').replace(/\\\)/g, '');
    processed = processed.replace(/\\\[/g, '').replace(/\\\]/g, '');
    processed = processed.replace(/\$/g, '');
    processed = processed.replace(/\\frac\{([^}]+)\}\{([^}]+)\}/g, '$1 per $2');
    processed = processed.replace(/\\times/g, 'kali');
    processed = processed.replace(/\^/g, ' pangkat ');
    // Remove complex math symbols or simplify
    processed = processed.replace(/\\begin\{[^}]+\}/g, '');
    processed = processed.replace(/\\end\{[^}]+\}/g, '');
    processed = processed.replace(/\\text\{([^}]+)\}/g, '$1');
    return processed;
  };

  const speakText = (text) => {
    if (!window.speechSynthesis) return;

    // Stop any existing speech
    window.speechSynthesis.cancel();

    const cleanText = preprocessMathText(text);
    const utterance = new SpeechSynthesisUtterance(cleanText);
    utterance.lang = 'id-ID';
    utterance.rate = 1.05; // Reduced rate for more natural speed (dialed back from 1.15)
    utterance.pitch = 1.02; // Slightly more balanced pitch

    utterance.onstart = () => setIsSpeaking(true);
    utterance.onend = () => setIsSpeaking(false);
    utterance.onerror = () => setIsSpeaking(false);

    // Optimized voice selection for "Si Pintar" persona across different platforms
    const getBestIndoVoice = () => {
      const voices = window.speechSynthesis.getVoices();

      // 1. Prioritize Google/Natural/Premium voices (usually highest quality)
      const premiumVoice = voices.find(v =>
        (v.name.includes('Google') || v.name.includes('Natural') || v.name.includes('Premium')) &&
        (v.lang.includes('id-ID') || v.lang.includes('id_ID') || v.lang === 'id')
      );
      if (premiumVoice) return premiumVoice;

      // 2. Platform-specific high quality fallbacks
      const platformVoice = voices.find(v =>
        (v.name.includes('Ardi') || v.name.includes('Gadis') || v.name.includes('Damayanti')) &&
        v.lang.includes('id')
      );
      if (platformVoice) return platformVoice;

      // 3. Generic Indonesian fallback
      return voices.find(v => v.lang.includes('id') || v.lang.includes('ID'));
    };

    const bestVoice = getBestIndoVoice();
    if (bestVoice) utterance.voice = bestVoice;

    window.speechSynthesis.speak(utterance);
  };

  const stopSpeaking = () => {
    if (window.speechSynthesis) {
      window.speechSynthesis.cancel();
      setIsSpeaking(false);
    }
  };

  // Auto-speak effect for new model messages
  useEffect(() => {
    if (autoSpeak && chatHistory.length > 0) {
      const lastMessage = chatHistory[chatHistory.length - 1];
      if (lastMessage.role === 'model' && !loading) {
        speakText(lastMessage.parts[0].text);
      }
    }
  }, [chatHistory, autoSpeak, loading]);

  // Rekomendasi lanjutan: hanya tampil setelah balasan Si Pintar selesai.
  // Prioritaskan saran dari AI (sudah kontekstual); fallback heuristik hanya pelengkap.
  const suggestions = useMemo(() => {
    if (loading || loadingHistory) return [];
    const lastMessage = chatHistory[chatHistory.length - 1];
    if (!lastMessage || lastMessage.role !== 'model') return [];
    const lastUserMessage = [...chatHistory].reverse().find((message) => message.role === 'user');
    const userText = lastUserMessage?.parts?.[0]?.text || '';
    const fromAi = Array.isArray(lastMessage.suggestions)
      ? lastMessage.suggestions.filter((item) => typeof item === 'string' && item.trim()).slice(0, 3)
      : [];

    if (fromAi.length >= 3) return fromAi;

    const fallback = getChatSuggestions(
      lastMessage.parts?.[0]?.text || '',
      userText,
      chatHistory.length,
      3
    );
    return [...fromAi, ...fallback.filter((item) => !fromAi.includes(item))].slice(0, 3);
  }, [chatHistory, loading, loadingHistory]);

  useEffect(() => {
    if (settingsProfile) {
      setUserProfile(settingsProfile);
      fetchLiveContext();
    }
  }, [settingsProfile, activeSemester, academicYear]);

  // Ambil prompt dari URL sekali saat mount, lalu bersihkan URL agar tidak dibaca ulang
  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const initialPrompt = params.get('prompt');

    if (initialPrompt) {
      pendingPromptRef.current = initialPrompt;
      window.history.replaceState({}, '', window.location.pathname);
    }
  }, []);

  // Kirim prompt URL setelah profil siap. Jangan timpa ketikan user yang sudah mulai.
  useEffect(() => {
    const prompt = pendingPromptRef.current;
    if (!prompt || !userProfile || loading || loadingHistory || promptSentRef.current || userTypedRef.current) return;

    promptSentRef.current = true;
    pendingPromptRef.current = null;
    handleSendMessage(prompt);
  }, [userProfile, loading, loadingHistory]);

  useEffect(() => {
    if (userProfile && chatHistory.length === 1 && (chatHistory[0].parts[0].text.includes("Selamat datang") || chatHistory[0].parts[0].text.includes("Halo! Saya Si Pintar"))) {
      const hour = new Date().getHours();
      let greetingTime;
      if (hour < 11) greetingTime = "pagi";
      else if (hour < 15) greetingTime = "siang";
      else if (hour < 19) greetingTime = "sore";
      else greetingTime = "malam";

      const userName = userProfile.name || userProfile.email.split('@')[0];
      const userTitle = userProfile.title || "Bpk/Ibu";
      const greetingMessage = {
        role: 'model',
        parts: [{
          text: `Halo, selamat ${greetingTime} ${userTitle} ${userName}! 👋 Senang bisa ngobrol lagi. Hari ini ada yang bisa Si Pintar bantu buat bikin ngajar jadi lebih ringan?`
        }]
      };
      setChatHistory([greetingMessage]);
    }
  }, [userProfile, chatHistory, setChatHistory]);

  const scrollToBottom = () => {
    if (chatContainerRef.current) {
      chatContainerRef.current.scrollTo({
        top: chatContainerRef.current.scrollHeight,
        behavior: 'smooth'
      });
    }
  };

  useEffect(() => {
    scrollToBottom();
  }, [chatHistory, loading]);

  const handleInputChange = (e) => {
    userTypedRef.current = true;
    setInput(e.target.value);
  };

  const autoResizeTextarea = () => {
    if (textareaRef.current) {
      textareaRef.current.style.height = 'auto'; // Reset height
      textareaRef.current.style.height = `${Math.min(textareaRef.current.scrollHeight, 120)}px`; // Limit max height
    }
  };

  // Ukur tinggi textarea setelah React meng-commit nilai baru, bukan di onChange.
  // scrollHeight yang dibaca di onChange masih berisi teks lama dan memaksa reflow tiap ketikan.
  useLayoutEffect(() => {
    autoResizeTextarea();
  }, [input]);

  // --- Voice Input Logic ---
  useEffect(() => {
    const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;

    if (SpeechRecognition && typeof SpeechRecognition === 'function') {
      try {
        const recognition = new SpeechRecognition();
        recognition.continuous = false; // Stop after one sentence/phrase for better UX in chat
        recognition.interimResults = false;
        recognition.lang = 'id-ID'; // Indonesian

        recognition.onstart = () => {
          setIsListening(true);
        };

        recognition.onend = () => {
          setIsListening(false);
        };

        recognition.onresult = (event) => {
          const transcript = event.results[0][0].transcript;
          userTypedRef.current = true;
          setInput(prev => {
            const newValue = prev ? `${prev} ${transcript}` : transcript;
            return newValue;
          });
          // Tinggi textarea diurus oleh useLayoutEffect([input])
        };

        recognition.onerror = (event) => {
          console.error("Speech recognition error", event.error);
          setIsListening(false);
          toast.error("Gagal mengenali suara. Pastikan izin mikrofon aktif.");
        };

        recognitionRef.current = recognition;
      } catch (e) {
        console.error("Audio Assistant: SpeechRecognition failed", e);
      }
    } else {
      console.warn("Browser does not support Speech Recognition");
    }
  }, []);

  const toggleListening = () => {
    if (!recognitionRef.current) {
      toast.error("Browser Anda tidak mendukung fitur suara.");
      return;
    }

    if (isListening) {
      recognitionRef.current.stop();
    } else {
      recognitionRef.current.start();
    }
  };

  const compressImage = (file) => {
    return new Promise((resolve) => {
      const reader = new FileReader();
      reader.readAsDataURL(file);
      reader.onload = (event) => {
        const img = new window.Image();
        img.src = event.target.result;
        img.onload = () => {
          const canvas = document.createElement('canvas');
          let width = img.width;
          let height = img.height;
          const MAX_WIDTH = 1024;
          const MAX_HEIGHT = 1024;

          if (width > height) {
            if (width > MAX_WIDTH) {
              height *= MAX_WIDTH / width;
              width = MAX_WIDTH;
            }
          } else {
            if (height > MAX_HEIGHT) {
              width *= MAX_HEIGHT / height;
              height = MAX_HEIGHT;
            }
          }

          canvas.width = width;
          canvas.height = height;
          const ctx = canvas.getContext('2d');
          ctx.drawImage(img, 0, 0, width, height);

          // Compress to JPEG with 0.7 quality
          const dataUrl = canvas.toDataURL('image/jpeg', 0.7);
          resolve(dataUrl);
        };
      };
    });
  };

  const handleImageUpload = async (e) => {
    const file = e.target.files[0];
    if (file) {
      // Basic size check before processing (allow large files to be processed, but maybe warn if HUGE)
      // Removing strict 5MB limit check here as we will compress it anyway, 
      // but let's keep a sanity check for extremely large files that might crash browser memory
      if (file.size > 20 * 1024 * 1024) {
        toast.error("File terlalu besar (Maks 20MB)");
        return;
      }

      const toastId = toast.loading("Mengompresi gambar...");
      try {
        const compressedBase64 = await compressImage(file);
        setSelectedImage(compressedBase64);
        toast.dismiss(toastId);
      } catch (error) {
        console.error("Compression failed", error);
        toast.error("Gagal memproses gambar");
        toast.dismiss(toastId);
      }
    }
  };

  const clearImage = () => {
    setSelectedImage(null);
    if (fileInputRef.current) fileInputRef.current.value = '';
  };
  // -------------------------

  const handleSendMessage = async (overrideText = null) => {
    const textToSend = overrideText ?? input;
    if (!textToSend.trim() && !selectedImage) return;

    // Construct user message object, potentially with image
    const userMessageContent = { role: 'user', parts: [{ text: textToSend }] };
    if (selectedImage) {
      // Store image in history for display (optional: you might want to optimize this for long history)
      // For display purposes, we can add a local property or just use the base64
      userMessageContent.image = selectedImage;
    }

    addMessageToHistory(userMessageContent);

    const currentInput = textToSend;
    const currentImage = selectedImage;

    setInput('');
    setSelectedImage(null);
    if (fileInputRef.current) fileInputRef.current.value = '';

    setLoading(true);

    try {
      // Pass the updated history to the generate function
      const updatedHistory = [...chatHistory, userMessageContent];
      // Pass image and live context explicitly to the service
      const response = await generateChatResponse(updatedHistory, currentInput, userProfile, geminiModel, currentImage, liveContext);

      const modelMessage = { role: 'model', parts: [{ text: response.content }] };
      if (response.suggestions?.length) {
        modelMessage.suggestions = response.suggestions;
      }
      addMessageToHistory(modelMessage);

    } catch (error) {
      console.error("Error generating content:", error);
      const errorMessage = { role: 'model', parts: [{ text: 'Maaf, terjadi kesalahan. Silakan coba lagi.' }] };
      addMessageToHistory(errorMessage);
      toast.error('Gagal merespons.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="flex flex-col h-[calc(100vh-144px)] md:h-[calc(100vh-104px)] bg-gray-50 dark:bg-gray-900 overflow-hidden">

      {/* Header with Clear Chat */}
      <div className="flex items-center justify-between px-4 py-3 bg-white dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700">
        <div className="flex items-center gap-2">
          <div className="p-2 bg-blue-100 dark:bg-blue-900/30 rounded-lg">
            <Bot className={`w-5 h-5 text-blue-600 dark:text-blue-400 transition-all duration-500 ${loading ? 'animate-pintar-think' : 'animate-pintar-float animate-pintar-breathe'}`} />
          </div>
          <div>
            <h2 className="font-bold text-gray-800 dark:text-gray-200 text-sm">Asisten Cerdas</h2>
            <p className="text-xs text-green-600 dark:text-green-400 flex items-center gap-1">
              <span className="w-1.5 h-1.5 rounded-full bg-green-500 animate-pulse"></span>
              Online • {geminiModel}
            </p>
          </div>
        </div>

        <div className="flex items-center gap-2">
          <button
            onClick={() => {
              if (isSpeaking) {
                stopSpeaking();
              } else {
                setAutoSpeak(!autoSpeak);
                toast.success(autoSpeak ? 'Suara otomatis MATI' : 'Suara otomatis NYALA');
              }
            }}
            className={`p-2 rounded-lg transition-all ${isSpeaking
              ? 'bg-purple-100 text-purple-600 animate-pulse'
              : autoSpeak
                ? 'bg-blue-50 text-blue-600'
                : 'text-gray-400 hover:bg-gray-100'
              }`}
            title={isSpeaking ? "Matikan Suara" : "Auto Read (Suara)"}
          >
            {isSpeaking ? <StopCircle size={18} /> : (autoSpeak ? <Volume2 size={18} /> : <VolumeX size={18} />)}
          </button>

          <button
            onClick={() => {
              setConfirmModal({
                isOpen: true,
                title: 'Hapus Chat',
                message: 'Apakah Anda yakin ingin menghapus seluruh riwayat percakapan ini secara permanen?',
                onConfirm: () => {
                  clearChat();
                  toast.success('Chat dibersihkan');
                  setConfirmModal(prev => ({ ...prev, isOpen: false }));
                }
              });
            }}
            className="p-2 text-gray-400 hover:text-red-500 hover:bg-red-50 dark:hover:bg-red-900/20 rounded-lg transition-all"
            title="Hapus Riwayat Chat"
          >
            <Trash2 size={18} />
          </button>
        </div>
      </div>

      <div ref={chatContainerRef} className="flex-1 overflow-y-auto p-4 custom-scrollbar">
        {loadingHistory ? (
          <div className="flex justify-center items-center h-full">
            <Loader className="w-8 h-8 text-blue-500 animate-spin" />
            <p className="ml-2 text-gray-500">Memuat riwayat percakapan...</p>
          </div>
        ) : (
          <>
            {chatHistory.map((message, index) => (
              <div key={index} className={`flex items-start gap-2 sm:gap-3 ${message.role === 'user' ? 'justify-end' : 'justify-start'} mb-4`}>
                {message.role === 'model' && <Bot className="w-6 h-6 sm:w-8 sm:h-8 text-blue-500 flex-shrink-0 animate-pintar-float" />}
                <div className={`chat-message p-3 rounded-[1.2rem] max-w-[85%] sm:max-w-lg break-words overflow-x-auto relative group ${message.role === 'user' ? 'bg-blue-600 text-white rounded-tr-none' : 'bg-gray-200 dark:bg-gray-800 text-gray-900 dark:text-white rounded-tl-none'}`}>
                  {message.role === 'model' && (
                    <button
                      onClick={() => speakText(message.parts[0].text)}
                      className="absolute -right-8 top-0 p-1 text-gray-400 hover:text-purple-600 opacity-0 group-hover:opacity-100 transition-all bg-white/80 dark:bg-gray-900/80 rounded-full shadow-sm"
                      title="Bacakan"
                    >
                      <Volume2 size={14} />
                    </button>
                  )}
                  {message.image && (
                    <div className="mb-2">
                      <img src={message.image} alt="User Upload" className="max-w-full rounded-lg max-h-60 border border-white/20" />
                    </div>
                  )}
                  {message.parts[0].text && (
                    <div className="markdown-content text-sm sm:text-base">
                      <ReactMarkdown
                        remarkPlugins={[remarkMath, remarkGfm]}
                        rehypePlugins={[rehypeKatex]}
                      >
                        {(() => {
                          let text = message.parts[0].text;
                          // Robust detection: if text contains \begin{...} but isn't wrapped in $$ or ```
                          // and it's not already within a code block or math block
                          if (text.includes('\\begin{') && !text.includes('$$')) {
                            // Simple auto-wrap for raw LaTeX blocks that AI failed to delimit
                            // Find blocks starting with \begin and ending with \end
                            text = text.replace(/(\\begin\{[a-z\*]+\}[\s\S]*?\\end\{[a-z\*]+\})/g, '$$\n$1\n$$');
                          }
                          return text;
                        })()}
                      </ReactMarkdown>
                    </div>
                  )}
                </div>
                {message.role === 'user' && <User className="w-6 h-6 sm:w-8 sm:h-8 text-gray-500 flex-shrink-0" />}
              </div>
            ))}
            {suggestions.length > 0 && (
              <div className="flex items-start gap-2 sm:gap-3 justify-start mb-4">
                <div className="w-6 h-6 sm:w-8 sm:h-8 flex-shrink-0" />
                <div className="max-w-[85%] sm:max-w-lg">
                  <div className="flex items-center gap-1.5 mb-1.5 text-xs font-medium text-gray-500 dark:text-gray-400">
                    <Sparkles size={13} className="text-purple-500" />
                    <span>Lanjutkan percakapan</span>
                  </div>
                  <div className="flex flex-wrap gap-2">
                    {suggestions.map((suggestion) => (
                      <button
                        key={suggestion}
                        type="button"
                        onClick={() => handleSendMessage(suggestion)}
                        disabled={loading || loadingHistory}
                        className="text-left text-xs sm:text-sm px-3 py-1.5 rounded-full border border-blue-200 dark:border-blue-700 bg-white dark:bg-gray-800 text-blue-700 dark:text-blue-300 hover:bg-blue-50 dark:hover:bg-blue-900/40 hover:border-blue-400 dark:hover:border-blue-500 shadow-sm transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                      >
                        {suggestion}
                      </button>
                    ))}
                  </div>
                </div>
              </div>
            )}
            {loading && (
              <div className="flex items-start gap-3 justify-start">
                <Bot className="w-8 h-8 text-blue-500 flex-shrink-0 animate-pintar-think" />
                <div className="p-3 rounded-lg bg-gray-200 dark:bg-gray-700">
                  <div className="typing-indicator">
                    <span></span>
                    <span></span>
                    <span></span>
                  </div>
                </div>
              </div>
            )}
          </>
        )}
      </div>
      <div className="p-3 sm:p-4 bg-white dark:bg-gray-800 border-t border-gray-200 dark:border-gray-700">
        {selectedImage && (
          <div className="mb-2 relative inline-block">
            <img src={selectedImage} alt="Preview" className="h-20 w-auto rounded-lg border border-gray-300 dark:border-gray-600 shadow-sm" />
            <button
              onClick={clearImage}
              className="absolute -top-2 -right-2 p-1 bg-red-500 text-white rounded-full hover:bg-red-600 shadow-md"
            >
              <X size={12} />
            </button>
          </div>
        )}
        <div className="flex items-center gap-2">
          {/* File Input */}
          <input
            type="file"
            ref={fileInputRef}
            onChange={handleImageUpload}
            accept="image/*"
            className="hidden"
          />

          {/* Image Upload Button */}
          <button
            onClick={() => fileInputRef.current?.click()}
            disabled={loading || loadingHistory}
            className="p-2 rounded-lg bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-300 flex items-center justify-center transition-all"
            title="Upload Gambar / Scan Soal"
          >
            <ImageIcon className="w-5 h-5" />
          </button>

          {/* Voice Input Button */}
          <button
            onClick={toggleListening}
            disabled={loading || loadingHistory}
            className={`p-2 rounded-lg flex items-center justify-center transition-all duration-300 ${isListening
              ? 'bg-red-500 text-white animate-pulse shadow-lg ring-2 ring-red-300'
              : 'bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-300'
              }`}
            title="Input Suara (Voice-to-Text)"
          >
            {isListening ? <MicOff className="w-5 h-5" /> : <Mic className="w-5 h-5" />}
          </button>

          <textarea
            ref={textareaRef}
            value={input}
            onChange={handleInputChange}
            onKeyPress={(e) => e.key === 'Enter' && !e.shiftKey && !loading && handleSendMessage()}
            placeholder={isListening ? "Mendengarkan..." : "Ketik pesan atau upload soal..."}
            className={`w-full p-2 border border-gray-300 dark:border-gray-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 dark:bg-gray-700 dark:text-white resize-none ${isListening ? 'ring-2 ring-red-400 border-red-400 bg-red-50 dark:bg-red-900/20 placeholder-red-400' : ''
              }`}
            disabled={loading || loadingHistory}
            rows={1}
          />
          <button
            onClick={() => handleSendMessage()}
            disabled={loading || loadingHistory || (!input.trim() && !selectedImage)}
            className="p-2 bg-blue-500 text-white rounded-lg hover:bg-blue-600 disabled:bg-gray-400 flex items-center justify-center transition-colors"
          >
            <Send className="w-5 h-5" />
          </button>
        </div>
      </div>
      {confirmModal.isOpen && (
        <Modal onClose={() => setConfirmModal(prev => ({ ...prev, isOpen: false }))}>
          <div className="text-center">
            <div className="mx-auto flex items-center justify-center h-16 w-16 rounded-full bg-red-100 mb-4">
              <Trash2 className="h-8 w-8 text-red-600" />
            </div>
            <h3 className="text-xl font-bold text-gray-900 dark:text-white mb-2">{confirmModal.title}</h3>
            <p className="text-gray-500 dark:text-gray-400 mb-6">{confirmModal.message}</p>
            <div className="flex gap-3 justify-center">
              <button
                onClick={() => setConfirmModal(prev => ({ ...prev, isOpen: false }))}
                className="px-6 py-2.5 bg-gray-100 text-gray-700 font-semibold rounded-xl hover:bg-gray-200 transition"
              >
                Batal
              </button>
              <button
                onClick={confirmModal.onConfirm}
                className="px-6 py-2.5 bg-red-600 text-white font-semibold rounded-xl hover:bg-red-700 shadow-lg shadow-red-200 dark:shadow-none transition"
              >
                Hapus
              </button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  );
};

export default AsistenGuruPage;