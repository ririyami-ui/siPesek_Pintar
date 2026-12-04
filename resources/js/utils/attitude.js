/**
 * Predikat nilai sikap dengan ambang seragam.
 * Dipakai oleh Rekapitulasi (nilai & pelanggaran) dan Rekap Individu
 * agar tidak ada lagi dua aturan ambang yang berbeda.
 */
export const getAttitudePredicate = (score) => {
    if (score >= 91) return 'Sangat Baik';
    if (score >= 81) return 'Baik';
    if (score >= 71) return 'Cukup';
    return 'Kurang';
};
