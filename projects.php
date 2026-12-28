<?php
// Определяем иконку
$icon_src = '';
if (!empty($work['url_ico'])) {
    $icon_src = htmlspecialchars($work['url_ico']);
}
?>

<div class="project-card">
    <?php if ($icon_src): ?>
        <div class="project-icon-wrapper">
            <img src="<?= $icon_src ?>" 
                 alt="Иконка <?= htmlspecialchars($work['name_game']) ?>"
                 class="project-icon"
                 onerror="this.parentElement.innerHTML='<div class=\'project-icon-placeholder\'>🌐</div>'">
        </div>
    <?php else: ?>
        <div class="project-icon-placeholder">🌐</div>
    <?php endif; ?>
    
    <div class="project-info">
        <h3><?= htmlspecialchars($work['name_game']) ?></h3>
        <!-- остальное содержимое карточки -->
    </div>
</div>