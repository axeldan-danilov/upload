<?php
/**
 * CSRF-защита
 * Генерация и проверка токенов для форм
 */

class CSRF {
    
    /**
     * Генерация CSRF-токена
     * Если токен уже есть в сессии — возвращает его, иначе создаёт новый
     */
    public static function generateToken() {
        // Запускаем сессию, если не запущена
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        // Если токена ещё нет — создаём
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        
        return $_SESSION['csrf_token'];
    }
    
    /**
     * Проверка CSRF-токена
     * Возвращает true, если токен совпадает с сессионным
     */
    public static function validateToken($token) {
        // Запускаем сессию, если не запущена
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        // Проверяем, что токен передан и совпадает
        return isset($_SESSION['csrf_token']) 
            && !empty($token) 
            && hash_equals($_SESSION['csrf_token'], $token);
    }
    
    /**
     * Сброс токена (после успешного использования)
     */
    public static function resetToken() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        unset($_SESSION['csrf_token']);
    }
}