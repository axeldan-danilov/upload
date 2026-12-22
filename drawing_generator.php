<?php
/**
 * Генератор HTML-страницы для номинации "Рисунок"
 * Вариант Б: генератор шаблонов с рандомизацией
 * Аннотация — ВСЕГДА в виде ссылки на скачивание
 * Картинки — сохраняют пропорции (object-fit: contain)
 */
class DrawingGenerator {
    
    private static $palettes = [
        ['bg' => '#f8f9fa', 'text' => '#333', 'accent' => '#667eea', 'card' => '#fff'],
        ['bg' => '#1a1a2e', 'text' => '#eee', 'accent' => '#e94560', 'card' => '#16213e'],
        ['bg' => '#f0f4f8', 'text' => '#2d3748', 'accent' => '#3182ce', 'card' => '#fff'],
        ['bg' => '#faf5ff', 'text' => '#553c9a', 'accent' => '#9f7aea', 'card' => '#fff'],
        ['bg' => '#fff5f5', 'text' => '#742a2a', 'accent' => '#fc8181', 'card' => '#fff'],
        ['bg' => '#f0fff4', 'text' => '#22543d', 'accent' => '#48bb78', 'card' => '#fff'],
        ['bg' => '#fffaf0', 'text' => '#7b341e', 'accent' => '#ed8936', 'card' => '#fff'],
        ['bg' => '#ebf8ff', 'text' => '#2a4365', 'accent' => '#4299e1', 'card' => '#fff'],
        ['bg' => '#fdf2f8', 'text' => '#702459', 'accent' => '#d53f8c', 'card' => '#fff'],
        ['bg' => '#f7fafc', 'text' => '#1a202c', 'accent' => '#2d3748', 'card' => '#fff'],
        ['bg' => '#fffbf0', 'text' => '#744210', 'accent' => '#d69e2e', 'card' => '#fff'],
        ['bg' => '#e6fffa', 'text' => '#234e52', 'accent' => '#319795', 'card' => '#fff'],
    ];
    
    private static $layouts = ['grid', 'masonry', 'carousel', 'single', 'vertical', 'diagonal'];
    private static $fonts = ['Georgia, serif', 'Arial, sans-serif', 'Verdana, sans-serif', 
                             'Tahoma, sans-serif', 'Trebuchet MS, sans-serif', 'Courier New, monospace',
                             'Palatino, serif', 'Times New Roman, serif'];
    private static $animations = ['fade', 'slide', 'zoom', 'none', 'bounce'];
    
    /**
     * Описания форматов для пользователя
     */
    private static $format_descriptions = [
        'pdf'  => 'Документ PDF',
        'doc'  => 'Документ Word (DOC)',
        'docx' => 'Документ Word (DOCX)',
        'odt'  => 'Документ OpenDocument (ODT)',
        'rtf'  => 'Документ RTF',
        'ppt'  => 'Презентация PowerPoint (PPT)',
        'pptx' => 'Презентация PowerPoint (PPTX)',
        'odp'  => 'Презентация OpenDocument (ODP)',
        'xls'  => 'Таблица Excel (XLS)',
        'xlsx' => 'Таблица Excel (XLSX)',
        'ods'  => 'Таблица OpenDocument (ODS)',
        'csv'  => 'Таблица CSV',
        'txt'  => 'Текстовый файл',
        'md'   => 'Документ Markdown',
        'html' => 'HTML-документ',
        'htm'  => 'HTML-документ',
    ];
    
    public static function generate($data) {
        // Seed для детерминированной уникальности
        $seed = crc32($data['name'] . $data['date'] . $data['user_id']);
        mt_srand($seed);
        
        $palette = self::$palettes[mt_rand(0, count(self::$palettes) - 1)];
        $layout = self::$layouts[mt_rand(0, count(self::$layouts) - 1)];
        $font = self::$fonts[mt_rand(0, count(self::$fonts) - 1)];
        $animation = self::$animations[mt_rand(0, count(self::$animations) - 1)];
        
        // Экранирование HTML
        $name = htmlspecialchars($data['name'], ENT_QUOTES, 'UTF-8');
        $fio = htmlspecialchars($data['fio'], ENT_QUOTES, 'UTF-8');
        $description = htmlspecialchars($data['description'], ENT_QUOTES, 'UTF-8');
        
        // HTML картинок
        $images_html = '';
        foreach ($data['images'] as $i => $img) {
            $img_escaped = htmlspecialchars($img, ENT_QUOTES, 'UTF-8');
            $images_html .= "<img src=\"{$img_escaped}\" alt=\"Рисунок " . ($i + 1) . "\" class=\"gallery-img\">\n";
        }
        
        // Блок аннотации (всегда ссылка на скачивание)
        $annotation_block = self::renderAnnotation($data['annotation_file']);
        
        // CSS
        $css = self::getCSS($palette, $layout, $font, $animation);
        
        return <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$name} — Планета Web</title>
    <style>
{$css}
    </style>
</head>
<body>
    <header class="header">
        <h1>{$name}</h1>
        <p class="author">{$fio}</p>
        <p class="description">{$description}</p>
    </header>
    
    <main class="gallery gallery-{$layout}">
{$images_html}
    </main>
    
    {$annotation_block}
    
    <footer class="footer">
        <p class="copyright">© {$data['year']} Конкурс «Планета Web»</p>
    </footer>
</body>
</html>
HTML;
    }
    
    /**
     * Рендеринг блока аннотации — ВСЕГДА ссылка на скачивание
     * Работает для любого формата: PDF, DOCX, TXT, MD и т.д.
     */
    private static function renderAnnotation($annotation_file) {
        $ext = strtolower(pathinfo($annotation_file, PATHINFO_EXTENSION));
        $escaped = htmlspecialchars($annotation_file, ENT_QUOTES, 'UTF-8');
        
        $description = isset(self::$format_descriptions[$ext]) ? self::$format_descriptions[$ext] : 'Файл';
        
        return <<<HTML
    <section class="annotation-download">
        <h2>📄 Аннотация к работе</h2>
        <p class="annotation-desc">{$description} можно скачать и открыть в соответствующем приложении:</p>
        <a href="{$escaped}" download class="btn-annotation">
            ⬇️ Скачать аннотацию (.{$ext})
        </a>
    </section>
HTML;
    }
    
    /**
     * Генерация CSS с учётом палитры, layout, шрифта и анимации
     * КАРТИНКИ: сохраняют пропорции через object-fit: contain
     */
    private static function getCSS($palette, $layout, $font, $animation) {
        $base = "
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: {$font}; 
            background: {$palette['bg']}; 
            color: {$palette['text']};
            line-height: 1.6;
        }
        .header {
            text-align: center;
            padding: 60px 20px 40px;
            background: linear-gradient(135deg, {$palette['accent']}22, {$palette['accent']}11);
        }
        .header h1 {
            font-size: 2.5em;
            margin-bottom: 15px;
            color: {$palette['accent']};
        }
        .author {
            font-size: 1.2em;
            opacity: 0.8;
            margin-bottom: 20px;
        }
        .description {
            max-width: 800px;
            margin: 0 auto;
            font-size: 1.1em;
            line-height: 1.8;
        }
        .gallery {
            padding: 40px 20px;
            max-width: 1400px;
            margin: 0 auto;
        }
        
        /* ===== ГЛАВНОЕ: сохранение пропорций картинок ===== */
        .gallery-img {
            display: block;
            max-width: 100%;
            max-height: 80vh;
            width: auto;
            height: auto;
            object-fit: contain;
            border-radius: 12px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.15);
            transition: transform 0.3s;
            margin: 0 auto;
        }
        .gallery-img:hover {
            transform: scale(1.02);
        }
        
        .footer {
            text-align: center;
            padding: 40px 20px;
            background: {$palette['card']};
        }
        .copyright {
            opacity: 0.6;
            font-size: 0.9em;
        }
        .annotation-download {
            padding: 60px 20px;
            max-width: 800px;
            margin: 0 auto;
            text-align: center;
        }
        .annotation-download h2 {
            color: {$palette['accent']};
            margin-bottom: 20px;
            font-size: 1.8em;
        }
        .annotation-desc {
            margin-bottom: 25px;
            font-size: 1.1em;
            opacity: 0.8;
        }
        .btn-annotation {
            display: inline-block;
            padding: 12px 30px;
            background: {$palette['accent']};
            color: white;
            text-decoration: none;
            border-radius: 50px;
            font-weight: 600;
            transition: all 0.3s;
        }
        .btn-annotation:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.2);
        }
        ";
        
        // Layout-specific стили — ВСЕ с object-fit: contain
        $layout_css = '';
        switch ($layout) {
            case 'grid':
                $layout_css = "
                .gallery-grid { 
                    display: grid; 
                    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); 
                    gap: 30px; 
                    align-items: start;
                }
                .gallery-grid .gallery-img {
                    width: 100%;
                    max-height: 70vh;
                }";
                break;
                
            case 'masonry':
                $layout_css = "
                .gallery-masonry { 
                    column-count: 3; 
                    column-gap: 30px; 
                }
                .gallery-masonry .gallery-img { 
                    break-inside: avoid; 
                    margin-bottom: 30px;
                    width: 100%;
                    max-height: none;
                }
                @media (max-width: 900px) { .gallery-masonry { column-count: 2; } }
                @media (max-width: 600px) { .gallery-masonry { column-count: 1; } }";
                break;
                
            case 'carousel':
                $layout_css = "
                .gallery-carousel { 
                    display: flex; 
                    overflow-x: auto; 
                    gap: 30px; 
                    scroll-snap-type: x mandatory;
                    padding-bottom: 20px;
                    align-items: flex-start;
                }
                .gallery-carousel .gallery-img { 
                    scroll-snap-align: center; 
                    flex: 0 0 auto;
                    max-width: 80vw;
                    max-height: 70vh;
                }";
                break;
                
            case 'single':
                $layout_css = "
                .gallery-single { 
                    display: flex; 
                    flex-direction: column; 
                    align-items: center; 
                    gap: 40px; 
                }
                .gallery-single .gallery-img {
                    max-height: 80vh;
                }
                .gallery-single .gallery-img:first-child { 
                    max-width: 90%; 
                }
                .gallery-single .gallery-img:not(:first-child) { 
                    max-width: 60%; 
                }";
                break;
                
            case 'vertical':
                $layout_css = "
                .gallery-vertical { 
                    display: flex; 
                    flex-direction: column; 
                    align-items: center;
                    gap: 60px; 
                }
                .gallery-vertical .gallery-img { 
                    max-height: 80vh; 
                    max-width: 90%;
                }";
                break;
                
            case 'diagonal':
                $layout_css = "
                .gallery-diagonal { 
                    display: grid; 
                    grid-template-columns: repeat(2, 1fr); 
                    gap: 30px; 
                    align-items: start;
                }
                .gallery-diagonal .gallery-img {
                    width: 100%;
                    max-height: 70vh;
                }
                .gallery-diagonal .gallery-img:nth-child(even) { 
                    margin-top: 40px; 
                }
                @media (max-width: 700px) { .gallery-diagonal { grid-template-columns: 1fr; } }";
                break;
        }
        
        // Animation — только transform/opacity, без изменения размеров
        $anim_css = '';
        switch ($animation) {
            case 'fade':
                $anim_css = ".gallery-img { animation: fadeIn 1s ease-in; } @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }";
                break;
            case 'slide':
                $anim_css = ".gallery-img { animation: slideIn 0.8s ease-out; } @keyframes slideIn { from { transform: translateY(30px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }";
                break;
            case 'zoom':
                $anim_css = ".gallery-img { animation: zoomIn 0.6s ease-out; } @keyframes zoomIn { from { transform: scale(0.8); opacity: 0; } to { transform: scale(1); opacity: 1; } }";
                break;
            case 'bounce':
                $anim_css = ".gallery-img { animation: bounceIn 0.8s; } @keyframes bounceIn { 0% { transform: scale(0.3); opacity: 0; } 50% { transform: scale(1.05); } 70% { transform: scale(0.9); } 100% { transform: scale(1); opacity: 1; } }";
                break;
        }
        
        return $base . "\n" . $layout_css . "\n" . $anim_css;
    }
}