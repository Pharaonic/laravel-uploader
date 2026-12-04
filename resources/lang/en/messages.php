<?php

declare(strict_types=1);

return [
    // Uploads
    'path_missing' => 'The file path does not exist.',
    'processing_type' => 'The processing option must be an Image, Video or Audio instance.',
    'processing_and_thumbnail' => 'Use either the thumbnail option or processing options, not both.',
    'processing_mismatch' => ':type processing does not apply to a [:mime] file.',
    'thumbnail_size' => 'You have to set width or height thumbnail\'s option.',
    'not_found' => 'File Not Found.',
    'temporary_url' => 'The driver :disk does not support temporary URLs.',
    'visibility_local' => 'Visibility is only available for S3.',
    'container' => 'The container did not resolve [:class].',

    // Images
    'image_resize' => 'Image resize needs a maximum width or height.',
    'image_quality' => 'Image quality must be between 1 and 100.',
    'image_format' => 'Unsupported image format [:format]; use one of: :formats.',
    'image_minimum' => 'The :name must be at least 1.',
    'image_size_unreadable' => 'The image size cannot be read, so it cannot be checked against max_pixels.',
    'image_too_large' => 'The image has more than :max pixels.',
    'image_temporary' => 'Unable to create a temporary image file.',
    'unsupported_image' => 'The image driver cannot process :what.',
    'unsupported_image_format' => 'The image driver cannot process the :format format.',
    'unsupported_image_type' => 'The image driver cannot process [:mime] files.',

    // Video
    'video_thumbnail_time' => 'The thumbnail time cannot be negative.',
    'video_thumbnail_width' => 'The thumbnail width must be at least 1.',
    'video_resize' => 'Video resize needs a maximum width or height.',
    'video_minimum' => 'The video :name must be at least 2.',
    'video_crf' => 'The CRF must be between 0 and 63.',
    'video_codec' => 'Unsupported video codec [:codec]; use one of: :codecs.',
    'video_format' => 'Unsupported video format [:format]; use one of: :formats.',
    'video_bitrate' => 'The video bitrate must be at least 1 kbit/s.',
    'video_frame_rate' => 'The frame rate must be between 1 and 240.',
    'video_crf_or_bitrate' => 'A video is compressed either by CRF or by bitrate, not both.',
    'video_format_codec' => 'The :format format does not support the :codec codec.',
    'video_codec_crf' => 'The :codec codec accepts a CRF between 0 and :max.',
    'video_frames_too_large' => 'The video frames have more than :max pixels.',
    'video_frame_size_unreadable' => 'The video frame size cannot be read.',
    'video_stream_missing' => 'The file has no video stream.',

    // Audio
    'audio_format' => 'Unsupported audio format [:format]; use one of: :formats.',
    'audio_bitrate' => 'The audio bitrate must be between 8 and 512 kbit/s.',
    'audio_sample_rate' => 'Unsupported sample rate [:rate]; use one of: :rates.',
    'audio_channels' => 'The channel count must be between 1 and 8.',
    'audio_lossless_bitrate' => 'The :format format is lossless and takes no bitrate.',
    'audio_mp3_channels' => 'The mp3 format takes at most 2 channels.',
    'audio_opus_rate' => 'The opus format takes a sample rate of 8000, 12000, 16000, 24000 or 48000 Hz.',
    'audio_needs_format' => 'Audio with the [:extension] extension needs a target format; call convert().',
    'audio_stream_missing' => 'The file has no audio stream.',

    // Media processing
    'missing_binary' => 'Media processing needs :name, which was not found at [:binary]. Install it or set pharaonic.uploader.ffmpeg.',
    'missing_encoder' => 'The installed FFmpeg has no [:encoder] encoder.',
    'ffprobe_unreadable' => 'FFprobe could not read the media file.',
    'binary_start' => 'Unable to start :binary.',
    'binary_timeout' => ':binary timed out after :seconds seconds.',
    'binary_failed' => ':binary failed: :error',
    'binary_unknown_error' => 'unknown error',
    'media_unreadable' => 'The file is not a readable media file: :error',
    'media_nothing_to_run' => 'The upload has no media processing to run.',
    'media_original_missing' => 'The original file is missing from the disk.',
    'media_temporary_write' => 'Unable to write a temporary media file.',
    'media_temporary' => 'Unable to create a temporary media file.',
    'media_disk' => 'The [:disk] disk cannot store files.',
    'media_store_failed' => 'Unable to store the processed file.',
    'media_no_output' => 'FFmpeg wrote no output.',

    // uploader:process
    'command_status' => 'The --status option takes pending, failed and/or processing.',
    'command_none' => 'No uploads to process.',
    'command_would_queue' => ':count upload(s) would be queued: :ids.',
    'command_apply' => 'Run again with --apply to queue them.',
    'command_queued' => ':count upload(s) queued.',
];
