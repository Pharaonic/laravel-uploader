<?php

declare(strict_types=1);

return [
    // Uploads
    'path_missing' => 'مسار الملف غير موجود.',
    'processing_type' => 'يجب أن يكون خيار المعالجة كائنًا من النوع Image أو Video أو Audio.',
    'processing_and_thumbnail' => 'استخدم خيار الصورة المصغرة أو خيارات المعالجة، وليس كليهما.',
    'processing_mismatch' => 'معالجة :type لا تنطبق على ملف من النوع [:mime].',
    'thumbnail_size' => 'يجب تحديد عرض الصورة المصغرة أو ارتفاعها.',
    'not_found' => 'الملف غير موجود.',
    'temporary_url' => 'المشغّل :disk لا يدعم الروابط المؤقتة.',
    'visibility_local' => 'التحكم في الظهور متاح فقط مع S3.',
    'container' => 'تعذّر على الحاوية إنشاء [:class].',

    // Images
    'image_resize' => 'يتطلب تغيير حجم الصورة تحديد أقصى عرض أو ارتفاع.',
    'image_quality' => 'يجب أن تكون جودة الصورة بين 1 و100.',
    'image_format' => 'صيغة الصورة [:format] غير مدعومة؛ استخدم إحدى الصيغ: :formats.',
    'image_minimum' => 'يجب ألا تقل قيمة :name عن 1.',
    'image_size_unreadable' => 'تعذّرت قراءة أبعاد الصورة، لذا لا يمكن مقارنتها بقيمة max_pixels.',
    'image_too_large' => 'تحتوي الصورة على أكثر من :max بكسل.',
    'image_temporary' => 'تعذّر إنشاء ملف صورة مؤقت.',
    'unsupported_image' => 'لا يستطيع مشغّل الصور معالجة :what.',
    'unsupported_image_format' => 'لا يستطيع مشغّل الصور معالجة الصيغة :format.',
    'unsupported_image_type' => 'لا يستطيع مشغّل الصور معالجة ملفات [:mime].',

    // Video
    'video_thumbnail_time' => 'لا يمكن أن يكون وقت الصورة المصغرة سالبًا.',
    'video_thumbnail_width' => 'يجب ألا يقل عرض الصورة المصغرة عن 1.',
    'video_resize' => 'يتطلب تغيير حجم الفيديو تحديد أقصى عرض أو ارتفاع.',
    'video_minimum' => 'يجب ألا تقل قيمة :name للفيديو عن 2.',
    'video_crf' => 'يجب أن تكون قيمة CRF بين 0 و63.',
    'video_codec' => 'ترميز الفيديو [:codec] غير مدعوم؛ استخدم أحد الترميزات: :codecs.',
    'video_format' => 'صيغة الفيديو [:format] غير مدعومة؛ استخدم إحدى الصيغ: :formats.',
    'video_bitrate' => 'يجب ألا يقل معدل بت الفيديو عن 1 كيلوبت/ث.',
    'video_frame_rate' => 'يجب أن يكون معدل الإطارات بين 1 و240.',
    'video_crf_or_bitrate' => 'يُضغط الفيديو إما بقيمة CRF أو بمعدل البت، وليس بكليهما.',
    'video_format_codec' => 'الصيغة :format لا تدعم الترميز :codec.',
    'video_codec_crf' => 'يقبل الترميز :codec قيمة CRF بين 0 و:max.',
    'video_frames_too_large' => 'تحتوي إطارات الفيديو على أكثر من :max بكسل.',
    'video_frame_size_unreadable' => 'تعذّرت قراءة أبعاد إطار الفيديو.',
    'video_stream_missing' => 'لا يحتوي الملف على مسار فيديو.',

    // Audio
    'audio_format' => 'صيغة الصوت [:format] غير مدعومة؛ استخدم إحدى الصيغ: :formats.',
    'audio_bitrate' => 'يجب أن يكون معدل بت الصوت بين 8 و512 كيلوبت/ث.',
    'audio_sample_rate' => 'معدل العينات [:rate] غير مدعوم؛ استخدم أحد المعدلات: :rates.',
    'audio_channels' => 'يجب أن يكون عدد القنوات بين 1 و8.',
    'audio_lossless_bitrate' => 'الصيغة :format بلا فقدان ولا تقبل معدل بت.',
    'audio_mp3_channels' => 'تقبل صيغة mp3 قناتين على الأكثر.',
    'audio_opus_rate' => 'تقبل صيغة opus معدل عينات 8000 أو 12000 أو 16000 أو 24000 أو 48000 هرتز.',
    'audio_needs_format' => 'يحتاج الصوت ذو الامتداد [:extension] إلى صيغة هدف؛ استدعِ convert().',
    'audio_stream_missing' => 'لا يحتوي الملف على مسار صوت.',

    // Media processing
    'missing_binary' => 'تحتاج معالجة الوسائط إلى :name، ولم يُعثر عليه في [:binary]. ثبّته أو اضبط pharaonic.uploader.ffmpeg.',
    'missing_encoder' => 'نسخة FFmpeg المثبتة لا تحتوي على المرمّز [:encoder].',
    'ffprobe_unreadable' => 'تعذّر على FFprobe قراءة ملف الوسائط.',
    'binary_start' => 'تعذّر تشغيل :binary.',
    'binary_timeout' => 'تجاوز :binary المهلة بعد :seconds ثانية.',
    'binary_failed' => 'فشل :binary: :error',
    'binary_unknown_error' => 'خطأ غير معروف',
    'media_unreadable' => 'الملف ليس ملف وسائط قابلًا للقراءة: :error',
    'media_nothing_to_run' => 'لا توجد معالجة وسائط مطلوبة لهذا الملف المرفوع.',
    'media_original_missing' => 'الملف الأصلي غير موجود على القرص.',
    'media_temporary_write' => 'تعذّرت كتابة ملف وسائط مؤقت.',
    'media_temporary' => 'تعذّر إنشاء ملف وسائط مؤقت.',
    'media_disk' => 'القرص [:disk] لا يستطيع تخزين الملفات.',
    'media_store_failed' => 'تعذّر تخزين الملف المعالَج.',
    'media_no_output' => 'لم يُنتج FFmpeg أي مخرجات.',

    // uploader:process
    'command_status' => 'يقبل الخيار --status القيم pending وfailed وprocessing.',
    'command_none' => 'لا توجد ملفات مرفوعة للمعالجة.',
    'command_would_queue' => 'سيُضاف :count ملف(ات) إلى الطابور: :ids.',
    'command_apply' => 'أعد التشغيل مع --apply لإضافتها إلى الطابور.',
    'command_queued' => 'أُضيف :count ملف(ات) إلى الطابور.',
];
