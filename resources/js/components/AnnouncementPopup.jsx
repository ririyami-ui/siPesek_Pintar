import React, { useState, useEffect, useCallback } from 'react';
import { Megaphone, Pin } from 'lucide-react';
import api from '../lib/axios';
import moment from 'moment';
import 'moment/locale/id';
import Modal from './Modal';

const AUDIENCE_LABEL = {
  all: 'Semua',
  admin: 'Admin',
  teacher: 'Guru',
  staff: 'Staf',
  student: 'Siswa',
  parent: 'Orang Tua',
};

const AUDIENCE_COLOR = {
  all: 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
  teacher: 'bg-indigo-100 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300',
  student: 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/40 dark:text-emerald-300',
  parent: 'bg-blue-100 text-blue-600 dark:bg-blue-900/40 dark:text-blue-300',
};

export default function AnnouncementPopup() {
  const [announcements, setAnnouncements] = useState([]);
  const [loading, setLoading] = useState(true);
  const [isOpen, setIsOpen] = useState(true);

  const fetchData = useCallback(async () => {
    try {
      const res = await api.get('/announcements');
      setAnnouncements(res.data?.data ?? []);
    } catch (err) {
      setAnnouncements([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    fetchData();
  }, [fetchData]);

  if (loading || !isOpen) return null;

  const visible = [...announcements].sort((a, b) => {
    if (a.is_pinned !== b.is_pinned) return a.is_pinned ? -1 : 1;
    return new Date(b.published_at || b.created_at) - new Date(a.published_at || a.created_at);
  });

  if (visible.length === 0) return null;

  return (
    <Modal
      onClose={() => setIsOpen(false)}
      size="sm"
      centered
      zIndex="z-[60]"
      maxHeight="70vh"
      bodyClassName="overflow-y-auto px-5 pb-5 pt-1"
    >
      <div className="space-y-3">
        <div className="flex items-center gap-2">
          <div className="p-1.5 rounded-lg bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-300">
            <Megaphone size={16} />
          </div>
          <div className="min-w-0">
            <h3 className="text-sm font-bold text-slate-800 dark:text-white">
              Pengumuman Sekolah
            </h3>
            <p className="text-[10px] text-slate-400">Info terbaru untuk wali murid</p>
          </div>
        </div>

        <div className="space-y-2">
          {visible.map((a) => (
            <div
              key={a.id}
              className="rounded-xl border border-slate-100 dark:border-white/10 bg-slate-50/60 dark:bg-slate-900/40 p-3"
            >
              <div className="flex items-start gap-2">
                <p className="flex-1 text-[13px] font-semibold leading-snug text-slate-800 dark:text-white">
                  {a.title}
                </p>
                {a.is_pinned && <Pin size={12} className="shrink-0 mt-0.5 text-rose-500" />}
              </div>
              <p className="mt-1 text-[11px] leading-relaxed text-slate-600 dark:text-slate-300 line-clamp-3 whitespace-pre-wrap">
                {a.content}
              </p>
              <div className="mt-2 flex items-center gap-2">
                <span className={`px-1.5 py-0.5 rounded text-[9px] font-bold uppercase tracking-wide ${AUDIENCE_COLOR[a.audience] || AUDIENCE_COLOR.all}`}>
                  {AUDIENCE_LABEL[a.audience] || a.audience}
                </span>
                <span className="text-[9px] font-medium text-slate-400">
                  {moment(a.published_at || a.created_at).locale('id').format('D MMM YYYY')}
                </span>
              </div>
            </div>
          ))}
        </div>

        <button
          type="button"
          onClick={() => setIsOpen(false)}
          className="w-full py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold hover:bg-indigo-700 transition-colors"
        >
          Tutup
        </button>
      </div>
    </Modal>
  );
}
