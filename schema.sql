-- ============================================================
-- Meeting Bot - MySQL Schema
-- Выполнить через phpMyAdmin или mysql CLI
-- ============================================================

CREATE DATABASE IF NOT EXISTS meeting_bot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE meeting_bot;

-- Встречи
CREATE TABLE meetings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) DEFAULT 'Планёрка',
    meeting_date DATE NOT NULL,
    meeting_time TIME DEFAULT NULL,
    location VARCHAR(255) DEFAULT NULL,
    duration_minutes INT DEFAULT NULL,
    audio_file_path VARCHAR(500) DEFAULT NULL,   -- путь к аудио (если хранить)
    raw_transcript TEXT,                          -- полный транскрипт Whisper
    summary TEXT,                                 -- краткое саммари GPT-4
    full_analysis JSON,                           -- полный JSON от GPT-4
    status ENUM('processing','done','error') DEFAULT 'processing',
    telegram_message_id BIGINT DEFAULT NULL,      -- ID сообщения в группе
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_date (meeting_date),
    INDEX idx_status (status)
) ENGINE=InnoDB;

-- Участники встречи
CREATE TABLE meeting_participants (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    name VARCHAR(255) NOT NULL,
    role VARCHAR(100) DEFAULT NULL,               -- роль: модератор, участник и т.д.
    mentioned_count INT DEFAULT 0,                -- сколько раз упомянут в транскрипте
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    INDEX idx_meeting (meeting_id)
) ENGINE=InnoDB;

-- Реплики (кто что сказал)
CREATE TABLE meeting_utterances (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    participant_name VARCHAR(255) DEFAULT 'Неизвестно',
    text TEXT NOT NULL,
    time_offset INT DEFAULT NULL,                 -- секунды от начала записи
    utterance_order INT DEFAULT 0,                -- порядок реплики
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    INDEX idx_meeting (meeting_id)
) ENGINE=InnoDB;

-- Решения, принятые на встрече
CREATE TABLE meeting_decisions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    decision_text TEXT NOT NULL,
    decision_order INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Задачи (action items)
CREATE TABLE meeting_tasks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    title VARCHAR(500) NOT NULL,
    description TEXT DEFAULT NULL,
    assignee VARCHAR(255) DEFAULT NULL,           -- ответственный
    due_date DATE DEFAULT NULL,
    priority ENUM('low','medium','high') DEFAULT 'medium',
    status ENUM('pending','in_progress','done','cancelled') DEFAULT 'pending',
    -- Интеграции
    todoist_task_id VARCHAR(100) DEFAULT NULL,
    bitrix_task_id VARCHAR(100) DEFAULT NULL,
    pushed_to_todoist TINYINT(1) DEFAULT 0,
    pushed_to_bitrix TINYINT(1) DEFAULT 0,
    pushed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    INDEX idx_meeting (meeting_id),
    INDEX idx_status (status),
    INDEX idx_assignee (assignee)
) ENGINE=InnoDB;

-- Лог обработки (для отладки)
CREATE TABLE processing_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT DEFAULT NULL,
    stage VARCHAR(100) NOT NULL,                  -- transcribe / analyze / save / notify
    status ENUM('start','success','error') NOT NULL,
    message TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_meeting (meeting_id)
) ENGINE=InnoDB;
