<?php
/**
 * Rate limiting — защита от спама и флуда
 * Ограничивает количество запросов от одного IP
 */

class RateLimiter {
    
    private $pdo;
    
    public function __construct($pdo) {
        $this->pdo = $pdo;
    }
    
    /**
     * Проверка, превышен ли лимит
     * 
     * @param string $identifier Идентификатор (обычно IP)
     * @param int $maxAttempts Максимальное количество попыток
     * @param int $periodSeconds Период в секундах (по умолчанию 1 час)
     * @return bool true если лимит превышен
     */
    public function isLimited($identifier, $maxAttempts, $periodSeconds = 3600) {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) FROM rate_limits 
            WHERE identifier = ? 
            AND UNIX_TIMESTAMP(created_at) > UNIX_TIMESTAMP() - ?
        ");
        $stmt->execute([$identifier, (int)$periodSeconds]);
        $count = (int)$stmt->fetchColumn();
        
        return $count >= $maxAttempts;
    }
    
    /**
     * Записать попытку
     * 
     * @param string $identifier Идентификатор
     */
    public function record($identifier) {
        $stmt = $this->pdo->prepare("
            INSERT INTO rate_limits (identifier) VALUES (?)
        ");
        $stmt->execute([$identifier]);
    }
    
    /**
     * Очистка старых записей (старше 24 часов)
     * Рекомендуется вызывать периодически
     */
    public function cleanup() {
        $stmt = $this->pdo->prepare("
            DELETE FROM rate_limits 
            WHERE UNIX_TIMESTAMP(created_at) < UNIX_TIMESTAMP() - 86400
        ");
        $stmt->execute();
        
        return $stmt->rowCount();
    }
    
    /**
     * Получить количество попыток за период
     * 
     * @param string $identifier Идентификатор
     * @param int $periodSeconds Период в секундах
     * @return int Количество попыток
     */
    public function getAttemptsCount($identifier, $periodSeconds = 1800) {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) FROM rate_limits 
            WHERE identifier = ? 
            AND UNIX_TIMESTAMP(created_at) > UNIX_TIMESTAMP() - ?
        ");
        $stmt->execute([$identifier, (int)$periodSeconds]);
        
        return (int)$stmt->fetchColumn();
    }
    
    /**
     * Сбросить все попытки для идентификатора
     * 
     * @param string $identifier Идентификатор
     */
    public function reset($identifier) {
        $stmt = $this->pdo->prepare("
            DELETE FROM rate_limits WHERE identifier = ?
        ");
        $stmt->execute([$identifier]);
    }
}