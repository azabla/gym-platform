<?php

use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

it('keeps uploads waiting to be saved on the server\'s private disk, even when the default disk is the public bucket', function () {
    config(['filesystems.default' => 's3']);

    expect(FileUploadConfiguration::isUsingS3())->toBeFalse()
        ->and(config('livewire.temporary_file_upload.disk'))->toBe('local')
        ->and(config('filesystems.disks.local.root'))->toBe(storage_path('app/private'))
        ->and(config('livewire.temporary_file_upload.cleanup'))->toBeTrue();
});
