# 🎤 Meeting Bot — Система записи и анализа планёрок

## Что делает система

1. **Принимает аудио** через Telegram бот или веб-интерфейс
2. **Транскрибирует** через OpenAI Whisper (лучший результат для русского языка)
3. **Анализирует** через GPT-4: извлекает участников, задачи, решения, реплики
4. **Отправляет саммари** в Telegram рабочую группу
5. **Сохраняет всё в MySQL** на твоём хостинге
6. **Пробрасывает задачи** в Todoist и Битрикс24 одновременно
7. **CRUD-интерфейс** для управления встречами и задачами

---

## Стек
- PHP 8.0+, MySQL 5.7+
- OpenAI API (Whisper + GPT-4)
- Telegram Bot API
- Todoist REST API v2
- Битрикс24 REST API

---

## Установка: пошагово

### Шаг 1 — Регистрация бота в Telegram

1. Открой [@BotFather](https://t.me/BotFather) в Telegram
2. Отправь `/newbot`
3. Придумай имя: `МойMeetingBot`
4. Придумай username: `my_meeting_bot`
5. Скопируй токен вида `5812345678:AAF...`

**Получить Chat ID рабочей группы:**
1. Добавь бота в группу
2. Отправь любое сообщение в группу
3. Открой: `https://api.telegram.org/botВАШ_ТОКЕН/getUpdates`
4. Найди `"chat":{"id": -1001234567890}` — это твой Group Chat ID (отрицательное число)

---

### Шаг 2 — OpenAI API

1. Зарегистрируйся на [platform.openai.com](https://platform.openai.com)
2. Раздел **API Keys** → **Create new secret key**
3. Пополни баланс на $10 (хватит на месяцы работы)
   - Стоимость: ~$0.006 за минуту аудио (Whisper)
   - GPT-4o: ~$0.005 за анализ одной встречи

---

### Шаг 3 — Todoist API

1. [todoist.com](https://todoist.com) → Настройки → Интеграции → **API**
2. Скопируй **API token**
3. Опционально: создай проект "Планёрки" и скопируй его ID из URL

---

### Шаг 4 — Битрикс24

1. Открой свой Битрикс24 → Приложения → **Вебхуки**
2. Добавь входящий вебхук с правами: `task`
3. Скопируй URL вида: `https://company.bitrix24.ru/rest/1/xxxxxxxxxxx/`
4. Найди свой User ID: Профиль → URL содержит `user/XXX/`

---

### Шаг 5 — Загрузка на хостинг

```bash
# Загружаем папку meeting-system в public_html/meeting-bot/
# Структура на сервере:
public_html/
  meeting-bot/
    config.php
    bot.php
    transcribe.php
    analyze.php
    save_meeting.php
    notify.php
    .htaccess
    setup_webhook.php
    integrations/
      todoist.php
      bitrix.php
    web/
      index.php
      meeting.php
      upload.php
    audio/        ← создай вручную, chmod 755
```

**Через cPanel File Manager:**
- Загрузи ZIP, распакуй
- Создай папку `audio/` внутри `meeting-bot/`
- Убедись что права на папку `audio/` — 755

---

### Шаг 6 — База данных

1. cPanel → **MySQL Databases** → создай БД `meeting_bot`
2. Создай пользователя, дай ALL PRIVILEGES на эту БД
3. cPanel → **phpMyAdmin** → выбери базу → вкладка **SQL**
4. Вставь содержимое файла `schema.sql` → Выполнить

---

### Шаг 7 — Настройка config.php

Открой `config.php` и заполни:

```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'meeting_bot');
define('DB_USER', 'твой_mysql_пользователь');
define('DB_PASS', 'твой_mysql_пароль');

define('TG_BOT_TOKEN', '5812345678:AAF...');
define('TG_GROUP_CHAT_ID', '-1001234567890');
define('TG_WEBHOOK_SECRET', 'придумай_случайную_строку_32chars');

define('OPENAI_API_KEY', 'sk-proj-...');

define('TODOIST_API_TOKEN', 'твой_токен_todoist');
define('TODOIST_PROJECT_ID', ''); // или ID проекта

define('BITRIX_WEBHOOK_URL', 'https://company.bitrix24.ru/rest/1/xxx/');
define('BITRIX_RESPONSIBLE_ID', 1);

define('AUDIO_STORAGE_PATH', __DIR__ . '/audio/');
define('APP_URL', 'https://yourdomain.com/meeting-bot');
```

---

### Шаг 8 — Регистрация Webhook

Открой в браузере (нужен HTTPS!):
```
https://yourdomain.com/meeting-bot/setup_webhook.php
```

Должно ответить: ✅ **Webhook зарегистрирован**

**После успеха — удали setup_webhook.php с сервера!**

---

### Шаг 9 — Проверка

1. Открой бота в Telegram, отправь `/start`
2. Запиши короткое голосовое (10-20 секунд) и отправь боту
3. Через 30-60 секунд должен прийти ответ
4. Проверь группу — там должно появиться саммари
5. Открой `https://yourdomain.com/meeting-bot/web/` — должна быть встреча

---

## Использование

### Вариант 1: Через Telegram
1. Запиши встречу на телефон (диктофон)
2. Открой бота, прикрепи файл или запиши голосовое
3. Можно добавить подпись — станет названием встречи
4. Через 1-3 минуты саммари придёт в группу

### Вариант 2: Через веб
1. Открой `https://yourdomain.com/meeting-bot/web/upload.php`
2. Загрузи файл, укажи название
3. Дождись обработки на странице

### Вариант 3: Granola или другой транскрибатор
1. Запиши встречу в Granola
2. Экспортируй транскрипт как текст
3. Отправь текстовым файлом боту (бот обработает)

---

## Веб-интерфейс

| URL | Описание |
|-----|----------|
| `/web/` | Список всех встреч с фильтрацией |
| `/web/meeting.php?id=X` | Детали встречи: итоги, задачи, транскрипт |
| `/web/upload.php` | Загрузка аудио через браузер |

**На странице встречи:**
- Вкладка **Итоги** — саммари, участники, решения
- Вкладка **Задачи** — список задач, изменение статуса, добавление, удаление
- Кнопка **Отправить задачи** — пробрасывает в Todoist + Битрикс24 одновременно
- Вкладка **Транскрипт** — кто что сказал с временными метками
- Вкладка **RAW** — полный текст Whisper

---

## Стоимость API

| Сервис | Стоимость |
|--------|-----------|
| Whisper | $0.006/мин = $0.36 за 1 час |
| GPT-4o | ~$0.005 за анализ встречи |
| **Итого за встречу 1 час** | **~$0.37** |
| **Бюджет $10** | **~27 часов встреч** |

---

## Проблемы и решения

**Бот не отвечает:**
- Проверь что HTTPS работает (Let's Encrypt в cPanel)
- Пересоздай webhook через `setup_webhook.php`

**Ошибка транскрипции:**
- Проверь баланс на platform.openai.com
- Файл > 25MB → нужен ffmpeg (уточни у хостера)

**Задачи не уходят в Битрикс:**
- Проверь Webhook URL в Битрикс (Приложения → Входящие вебхуки)
- Убедись что права включают `task`

**PHP timeout при больших файлах:**
- Добавь в начало bot.php: `set_time_limit(600);`
- Или в php.ini: `max_execution_time = 600`

---

## Структура файлов

```
meeting-bot/
├── config.php              ← ВСЕ настройки и ключи
├── bot.php                 ← Telegram webhook (точка входа)
├── transcribe.php          ← Whisper API
├── analyze.php             ← GPT-4 анализ
├── save_meeting.php        ← Запись в MySQL
├── notify.php              ← Уведомление в группу
├── setup_webhook.php       ← Запустить 1 раз, потом удалить
├── schema.sql              ← SQL структура БД
├── .htaccess               ← Защита файлов
├── audio/                  ← Папка для аудиофайлов (создать вручную)
├── integrations/
│   ├── todoist.php         ← Todoist REST API
│   └── bitrix.php          ← Битрикс24 REST API
└── web/
    ├── index.php           ← Список встреч
    ├── meeting.php         ← Детали + CRUD задач
    └── upload.php          ← Загрузка через браузер
```
