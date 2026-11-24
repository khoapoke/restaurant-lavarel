<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Cơ chế tự động ẩn bình luận theo mức độ vi phạm (Phương án 1A)
    |--------------------------------------------------------------------------
    | HIGH: Tự động đặt status = HIDDEN ngay khi khách gửi/sửa bình luận.
    | MEDIUM / LOW: Gắn cờ moderation.isFlagged = true để Admin lọc & xử lý.
    */
    'auto_hide_severities' => ['HIGH'],

    /*
    |--------------------------------------------------------------------------
    | Từ điển từ/cụm từ tục tĩu tiếng Việt CÓ DẤU (khớp chính xác dấu để tránh bắt nhầm)
    |--------------------------------------------------------------------------
    | Tránh xung đột với từ ẩm thực thông thường (đủ != đụ, lớn != lồn, cắt != cặc, đặt != địt).
    */
    'vietnamese_accented' => [
        'HIGH' => [
            'PROFANITY' => [
                'địt', 'địt mẹ', 'địt cụ', 'địt bố', 'địt con mẹ',
                'đụ', 'đụ má', 'đụ mẹ', 'đụ cha',
                'đéo', 'đéo hiểu', 'đéo ngon',
                'lồn', 'cái lồn', 'mặt lồn', 'vãi lồn', 'như lồn', 'xàm lồn',
                'cặc', 'con cặc', 'đầu cặc', 'như cặc', 'vãi cặc',
                'buồi', 'đầu buồi', 'ăn buồi',
                'cứt', 'ăn cứt', 'như cứt',
                'đĩ', 'con đĩ', 'đồ đĩ', 'phò', 'con phò',
                'mẹ kiếp', 'đồ khốn', 'khốn kiếp', 'chó má', 'đồ chó',
                'chó đẻ', 'súc vật', 'đồ súc vật', 'thằng chó', 'con chó',
                'đồ mất dạy', 'mất dạy', 'vô học', 'đồ vô học',
                'đồ rác rưởi', 'ngu như chó', 'óc chó', 'não chó',
            ],
        ],
        'MEDIUM' => [
            'INSULT' => [
                'khốn nạn', 'đồ khốn nạn', 'đồ ngu', 'ngu ngốc', 'ngu dốt',
                'ngu vãi', 'thằng ngu', 'con ngu', 'đần độn', 'ngu si',
                'rác rưởi', 'như rác', 'bẩn thỉu', 'kinh tởm', 'gớm ghiếc',
                'lừa đảo', 'quán lừa đảo', 'lừa gạt', 'ăn cướp', 'chặt chém vô lương tâm',
                'phế vật', 'vô dụng', 'đồ hèn', 'thất đức', 'khinh bỉ',
                'cút đi', 'biến đi', 'câm mồm', 'im mồm', 'ngậm mồm',
            ],
        ],
        'LOW' => [
            'PROFANITY' => [
                'vãi chưởng', 'vãi đái', 'vãi cứt', 'đệch', 'chết tiệt',
                'quái quỷ', 'như hạch', 'dở như hạch', 'hãm tài', 'hãm l',
                'tệ','kém','dở ẹt'
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Từ/cụm từ KHÔNG DẤU & viết tắt / teencode / tiếng Anh (khớp theo word-boundary)
    |--------------------------------------------------------------------------
    | Chỉ đưa các cụm không trùng nghĩa với từ tiếng Việt lịch sự khi bỏ dấu.
    */
    'normalized_ascii' => [
        'HIGH' => [
            'PROFANITY' => [
                'dit me', 'dit cu', 'dit bo', 'dit con me', 'dit nhau',
                'du ma', 'du me', 'du cha',
                'cai lon', 'mat lon', 'vai lon', 'nhu lon', 'xam lon',
                'con cac', 'dau cac', 'nhu cac', 'vai cac',
                'dau buoi', 'an buoi', 'nhu cut', 'an cut',
                'con di', 'do di', 'con pho',
                'me kiep', 'khon kiep', 'cho de', 'suc vat', 'oc cho', 'nao cho',
                'ngu nhu cho', 'thang cho', 'con cho', 'mat day', 'vo hoc',
                'dm', 'dmm', 'dcm', 'dkm', 'dmn', 'cml', 'clm', 'clmm', 'cmm', 'vcl', 'vkl',
                'fuck', 'fucking', 'fucked', 'fucker', 'motherfucker',
                'shit', 'bullshit', 'bitch', 'asshole', 'bastard', 'cunt', 'dickhead', 'whore', 'slut',
            ],
        ],
        'MEDIUM' => [
            'INSULT' => [
                'khon nan', 'do ngu', 'thang ngu', 'con ngu', 'ngu ngoc', 'ngu dot',
                'ngu vl', 'ngu vcl', 'ngu vkl', 'ngu vai', 'dan don', 'ngu si',
                'rac ruoi', 'nhu rac', 'ban thiu', 'lua dao', 'phe vat',
                'cam mom', 'im mom', 'ngam mom', 'cut di',
                'idiot', 'moron', 'stupid', 'trash', 'garbage', 'scam', 'scammer', 'pathetic',
            ],
            'SPAM' => [
                'tai xiu', 'ca do', 'lo de', 'nha cai', 'no hu', 'ban ca doi thuong',
                'kiem tien online', 'viec nhe luong cao', 'cho vay nang lai', 'vay tien nhanh',
            ],
        ],
        'LOW' => [
            'PROFANITY' => [
                'vl', 'cc', 'cl', 'wtf', 'stfu', 'lmao', 'vch', 'vai dai', 'chet tiet', 'nhu hach',
            ],
            'SPAM' => [
                'inbox zalo', 'lien he zalo', 'ket ban zalo', 'nhan tin telegram',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Regex phát hiện từ tục tĩu cố tình che ký tự (f*ck, l*n, c@c, đ*t, sh*t...)
    |--------------------------------------------------------------------------
    */
    'obfuscated_patterns' => [
        'HIGH' => [
            'PROFANITY' => [
                'f*ck' => '/(?<![\p{L}\p{N}])f[\*\@\#\$]+c?k(?:ing|er|ed)?(?![\p{L}\p{N}])/iu',
                'sh*t' => '/(?<![\p{L}\p{N}])sh[\*\@\#\$!1]+t(?![\p{L}\p{N}])/iu',
                'l*n' => '/(?<![\p{L}\p{N}])l[\*\@\#0]+n(?![\p{L}\p{N}])/iu',
                'c*c' => '/(?<![\p{L}\p{N}])c[\*\@\#4]+c(?![\p{L}\p{N}])/iu',
                'đ*t' => '/(?<![\p{L}\p{N}])đ[\*\@\#!1]+t(?![\p{L}\p{N}])/iu',
                'đ*o' => '/(?<![\p{L}\p{N}])đ[\*\@\#3]+o(?![\p{L}\p{N}])/iu',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Regex phát hiện Spam / Đường dẫn quảng cáo không phù hợp trong bình luận
    |--------------------------------------------------------------------------
    */
    'spam_patterns' => [
        'url' => '/(?:https?:\/\/|www\.|zalo\.me\/|t\.me\/|bit\.ly\/|tinyurl\.com\/)/iu',
        'repeated_chars' => '/(.)\1{9,}/u',
    ],
];
