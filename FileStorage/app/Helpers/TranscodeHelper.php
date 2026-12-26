<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace Plugins\FileStorage\Helpers;

use App\Helpers\ConfigHelper as FresnsConfigHelper;
use App\Helpers\FileHelper as FresnsFileHelper;
use App\Models\File as FileModel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver as Gd;
use Intervention\Image\Drivers\Imagick\Driver as Imagick;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;

class TranscodeHelper
{
    // image processing
    public static function imageProcessing(UploadedFile $file, FileModel $fileModel)
    {
        if (! $file) {
            return;
        }

        $configs = FresnsConfigHelper::fresnsConfigByItemKeys(ConfigHelper::imageConfigKeys());

        if ($configs['filestorage_image_processing_status'] == 'close') {
            return;
        }

        $params = [
            'config' => $configs['filestorage_image_processing_params']['config'] ?? 400,
            'ratio' => $configs['filestorage_image_processing_params']['ratio'] ?? 400,
            'square' => $configs['filestorage_image_processing_params']['square'] ?? 200,
            'big' => $configs['filestorage_image_processing_params']['big'] ?? 1500,
            'watermarkStatus' => $configs['filestorage_image_watermark_config']['status'] ?? 'close',
            'watermarkPosition' => $configs['filestorage_image_watermark_config']['position'] ?? 'center',
        ];

        $localStorage = Storage::build(config('filesystems.disks.local'));
        $publicStorage = Storage::build(config('filesystems.disks.public'));

        // file path
        $filePath = $publicStorage->path($fileModel->path);
        $tempFilePath = null;
        if ($configs['filestorage_image_driver'] != 'local') {
            $tempFilePath = $localStorage->putFile('temporary/images/original', $file);

            $filePath = $localStorage->path($tempFilePath);
        }

        // image manager
        $imageDriver = match ($configs['filestorage_image_processing_library'] ?? 'gd') {
            'gd' => new Gd(),
            'imagick' => new Imagick(),
            default => new Gd(),
        };
        $manager = new ImageManager($imageDriver);

        // image read
        try {
            $config = $manager->decodePath($filePath)->scaleDown(width: $params['config'])->sharpen(8);
            $ratio = $manager->decodePath($filePath)->scaleDown(width: $params['ratio'])->sharpen(8);
            $square = $manager->decodePath($filePath)->resizeDown($params['square'], $params['square'])->sharpen(8);
            $big = $manager->decodePath($filePath)->scaleDown(width: $params['big'])->sharpen(8);
        } catch (\Exception $e) {
            return;
        }

        // image watermark
        if ($params['watermarkStatus'] == 'open' && $configs['filestorage_image_watermark_file']) {
            $watermarkFile = FileModel::where('id', $configs['filestorage_image_watermark_file'])->first();

            if ($watermarkFile?->path) {
                $watermarkFilePath = $publicStorage->path($watermarkFile->path);

                if (file_exists($watermarkFilePath)) {
                    $imageWidth = $fileModel->width / 2;
                    $imageHeight = $fileModel->height / 2;

                    if ($watermarkFile->width < $imageWidth || $watermarkFile->height < $imageHeight) {
                        $big->insert($watermarkFilePath, alignment: $params['watermarkPosition']);
                    }
                }
            }
        }

        // file path
        $newFilePath = FresnsFileHelper::fresnsFilePathForImage('name-end', $fileModel->path);
        $storagePath = [
            'configPath' => storage_path('app/public/'.$newFilePath['configPath']),
            'ratioPath' => storage_path('app/public/'.$newFilePath['ratioPath']),
            'squarePath' => storage_path('app/public/'.$newFilePath['squarePath']),
            'bigPath' => storage_path('app/public/'.$newFilePath['bigPath']),
        ];

        // save format
        $format = match ($fileModel->extension) {
            'png' => Format::PNG,
            'webp' => Format::WEBP,
            'gif' => Format::GIF,
            default => Format::JPEG,
        };

        // save local
        if ($configs['filestorage_image_driver'] == 'local') {
            $config->encodeUsingFormat($format)->save($storagePath['configPath']);
            $ratio->encodeUsingFormat($format)->save($storagePath['ratioPath']);
            $square->encodeUsingFormat($format)->save($storagePath['squarePath']);
            $big->encodeUsingFormat($format)->save($storagePath['bigPath']);

            return true;
        }

        // save remote temporary file
        $temporaryPath = [
            'configPath' => $localStorage->path('temporary/'.$newFilePath['configPath']),
            'ratioPath' => $localStorage->path('temporary/'.$newFilePath['ratioPath']),
            'squarePath' => $localStorage->path('temporary/'.$newFilePath['squarePath']),
            'bigPath' => $localStorage->path('temporary/'.$newFilePath['bigPath']),
        ];
        $dir = dirname($temporaryPath['configPath']);
        if (! is_dir($dir)) {
            File::makeDirectory($dir, 0775, true);
        }
        $config->encodeUsingFormat($format)->save($temporaryPath['configPath']);
        $ratio->encodeUsingFormat($format)->save($temporaryPath['ratioPath']);
        $square->encodeUsingFormat($format)->save($temporaryPath['squarePath']);
        $big->encodeUsingFormat($format)->save($temporaryPath['bigPath']);

        // save to remote
        $diskConfig = ConfigHelper::disk(FileModel::TYPE_IMAGE);
        $fileDirectory = dirname($fileModel->path);

        $storage = Storage::build($diskConfig);

        $storage->putFileAs($fileDirectory, $temporaryPath['configPath'], basename($temporaryPath['configPath']));
        $storage->putFileAs($fileDirectory, $temporaryPath['ratioPath'], basename($temporaryPath['ratioPath']));
        $storage->putFileAs($fileDirectory, $temporaryPath['squarePath'], basename($temporaryPath['squarePath']));
        $storage->putFileAs($fileDirectory, $temporaryPath['bigPath'], basename($temporaryPath['bigPath']));

        // delete temporary file
        $imagePathArr = array_filter([
            $tempFilePath,
            'temporary/'.$newFilePath['configPath'],
            'temporary/'.$newFilePath['ratioPath'],
            'temporary/'.$newFilePath['squarePath'],
            'temporary/'.$newFilePath['bigPath'],
        ]);
        $localStorage->delete($imagePathArr);
    }
}
