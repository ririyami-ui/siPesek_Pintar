<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use ZipArchive;

class StudentPhotoController extends Controller
{
    /**
     * Upload and extract student photos from a ZIP file
     */
    public function uploadZip(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:zip|max:51200', // Max 50MB ZIP
        ]);

        $file = $request->file('file');
        $zip = new ZipArchive;
        
        if ($zip->open($file->getRealPath()) === TRUE) {
            $extractedCount = 0;
            $skippedCount = 0;
            $errors = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $filename = $zip->getNameIndex($i);
                $fileInfo = pathinfo($filename);
                
                // Only process image files (png, jpg, jpeg)
                $extension = strtolower($fileInfo['extension'] ?? '');
                if (!in_array($extension, ['png', 'jpg', 'jpeg'])) {
                    continue;
                }

                // Get file content to check size
                $content = $zip->getFromIndex($i);
                $sizeInKb = strlen($content) / 1024;

                if ($sizeInKb > 300) {
                    $skippedCount++;
                    $errors[] = "File {$filename} dilewati karena ukuran > 300KB ({$sizeInKb} KB)";
                    continue;
                }

                // Save to public/student_photos folder directly
                $targetDir = public_path('student_photos');
                if (!file_exists($targetDir)) {
                    mkdir($targetDir, 0755, true);
                }
                
                // Samakan ekstensi ke huruf kecil agar cocok dengan pencarian foto di model Student.
                $newFilename = $fileInfo['filename'] . '.' . $extension;
                file_put_contents($targetDir . DIRECTORY_SEPARATOR . $newFilename, $content);
                $extractedCount++;
            }

            $zip->close();

            return response()->json([
                'message' => 'Proses ekstraksi selesai',
                'extracted' => $extractedCount,
                'skipped' => $skippedCount,
                'details' => $errors
            ]);
        } else {
            return response()->json(['message' => 'Gagal membuka file ZIP'], 422);
        }
    }
}
