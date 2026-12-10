<?php
// Zips the contents of a folder with forward slashes in the paths, as the zip format says, so the zip extracts
// properly on Linux too. Windows PowerShell's Compress-Archive uses backslashes, which Linux treats as part of a file name.
//
// Usage: php zipdir.php <folder> <zip file>
// The folder's contents go in the top of the zip (not the folder itself), an existing zip file is replaced.
// {date} in the zip file name is replaced with the date and time, e.g. "{date}.zip" makes 2026-12-10_02.06.00.zip.

if($argc !== 3){
    fwrite(STDERR, "Usage: php zipdir.php <folder> <zip file>\n");
    exit(1);
}

$folder = realpath($argv[1]);
$zipFile = str_replace('{date}', date('Y-m-d_H.i.s'), $argv[2]);

if($folder === false || !is_dir($folder)){
    fwrite(STDERR, "Folder not found: " . $argv[1] . "\n");
    exit(1);
}

// Written to a temporary name first, so a zip inside the folder being zipped is not added to itself and a failure leaves no half zip.
$tempFile = $zipFile . '.tmp';
@unlink($tempFile);

$zip = new ZipArchive();
if($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true){
    fwrite(STDERR, "Cannot create " . $zipFile . "\n");
    exit(1);
}

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

$count = 0;
$skip = [realpath($zipFile) ?: '', realpath($tempFile) ?: ''];
foreach($files as $file){
    $path = $file->getPathname();
    if(in_array($path, $skip, true)){
        continue;
    }

    $name = str_replace('\\', '/', substr($path, strlen($folder) + 1));

    if($file->isDir()){
        $zip->addEmptyDir($name);
    }
    else{
        if(!$zip->addFile($path, $name)){
            fwrite(STDERR, "Cannot add " . $path . "\n");
            $zip->close();
            @unlink($tempFile);
            exit(1);
        }
        $count++;
    }
}

if(!$zip->close()){
    fwrite(STDERR, "Cannot write " . $zipFile . "\n");
    @unlink($tempFile);
    exit(1);
}

@unlink($zipFile);
if(!rename($tempFile, $zipFile)){
    fwrite(STDERR, "Cannot replace " . $zipFile . "\n");
    exit(1);
}

echo "Zipped " . $count . " files into " . $zipFile . "\n";
