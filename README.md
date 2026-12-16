# telegram_mtproto — модуль Telegram для MajorDoMo на полном MTProto API

Модуль сделан по образцу [majordomo-telegram](https://github.com/Anisan/majordomo-telegram) (автор Eraser): та же структура файлов, те же вкладки (пользователи, команды, события, история, лог) и те же публичные методы (`sendMessageToUser`, `sendImageToAdmin`, `sendPoll`, `editMessage` и т. д.). Вместо HTTP Bot API модуль подключается к Telegram напрямую по протоколу MTProto через библиотеку [MadelineProto](https://docs.madelineproto.xyz/) (ветка 8.x, схема TL layer 237).

## Чем отличается от оригинала

| | majordomo-telegram (Bot API) | telegram_mtproto |
|---|---|---|
| Протокол | HTTPS, api.telegram.org | MTProto, сервера Telegram (DC) напрямую |
| Вход | только токен бота | бот (токен) **или** обычный аккаунт (телефон + код + 2FA) |
| Размер файлов | скачивание 20 МБ, отправка 50 МБ | до 2 ГБ (4 ГБ с Premium) |
| Получение обновлений | long polling / webhook | постоянное соединение, push от Telegram |
| Методы | Bot API | любой метод из [core.telegram.org/methods](https://core.telegram.org/methods) через `$this->api()` |
| Новые возможности | — | реакции, пересылка, закрепление, прочтение, аудио с тегами, события «изменение сообщения», «любое MTProto-обновление», «запуск модуля», очередь отправки с повторами |
| Webhook | есть | не нужен (удалён) |

## Требования

- MajorDoMo (открытая версия, [sergejey/majordomo](https://github.com/sergejey/majordomo)).
- **PHP 8.2.4 или новее для CLI** (на нём работают циклы). Веб-часть модуля MadelineProto не загружает, но для единообразия лучше та же версия PHP.
- Расширения PHP: `json`, `xml`, `dom`, `mbstring`, `openssl`, `curl`, `zip`, желательно `gmp`, `uv`, `ffi`, `igbinary` (ускоряют работу).
- [Composer](https://getcomposer.org/).
- `api_id` и `api_hash` с [my.telegram.org/apps](https://my.telegram.org/apps).

Пример для Debian/Ubuntu:

```bash
sudo apt install php8.2-cli php8.2-mbstring php8.2-xml php8.2-gmp php8.2-curl php8.2-zip composer
```

## Установка

1. Скопировать содержимое архива в корень MajorDoMo (обычно `/var/www/html`), сохранив структуру каталогов:
   ```
   modules/telegram_mtproto/   — класс модуля, обработчик событий, composer.json
   templates/telegram_mtproto/ — шаблоны админки
   languages/                  — переводы
   scripts/cycle_telegram_mtproto.php — цикл
   img/modules/telegram_mtproto.png
   ```
2. Установить библиотеку:
   ```bash
   cd /var/www/html/modules/telegram_mtproto
   composer install --no-dev
   chown -R www-data:www-data vendor
   ```
3. В MajorDoMo: Панель управления → Маркет дополнений → «Обновить» (или открыть `/admin.php?action=telegram_mtproto`), модуль установит таблицы `tgm_*`.
4. Открыть модуль, нажать «Настройка», заполнить `api_id`, `api_hash`, выбрать режим:
   - **Бот**: указать токен от [@BotFather](https://t.me/BotFather);
   - **Аккаунт**: ничего больше не нужно, вход будет на вкладке «Авторизация».
5. Убедиться, что цикл `cycle_telegram_mtproto` запущен (Панель управления → Система → Циклы).
6. Вкладка «Авторизация»:
   - бот входит автоматически (или кнопка «Войти как бот»);
   - аккаунт: номер телефона → код из Telegram → облачный пароль (если включён) → при необходимости регистрация.

   Все шаги выполняет цикл, страница обновится сама.

Сессия хранится в `cms/telegram_mtproto/session.madeline` (каталог закрыт `.htaccess`). Не публикуйте этот каталог — с ним можно войти в аккаунт.

## Прокси

Настройка → «Использовать прокси», тип:

- **SOCKS5** — `host:port`, при необходимости логин и пароль (например, локальный Tor `127.0.0.1:9050`);
- **HTTP** — `host:port`, логин и пароль;
- **MTProxy** — `host:port` и секрет. Поддерживаются обычные секреты, `dd` и `ee` (fake TLS).

В поле адреса можно вставить готовую ссылку `tg://proxy?server=...&port=...&secret=...` (или `https://t.me/proxy?...`, `tg://socks?...`): при сохранении модуль сам разберёт её и подставит тип, адрес и секрет.

## Как это устроено

```
сценарий / веб-интерфейс ──► таблица tgm_queue ──► cycle_telegram_mtproto ──► Telegram (MTProto)
                                                       │
Telegram ──► TgmEventHandler (MadelineProto) ──► telegram_mtproto::processUpdate ──► события / команды / processCommand
```

- Веб-интерфейс и сценарии не держат соединение с Telegram. Вызов `sendMessage...` вне цикла ставит запрос в очередь и возвращает `['ok'=>true,'queued'=>ID]`. Цикл забирает очередь каждую секунду, выполняет запросы и повторяет их при ошибках (`FLOOD_WAIT` учитывается).
- Внутри кода событий и команд (они выполняются в цикле) вызовы выполняются сразу и возвращают результат Telegram.
- `TgmEventHandler.php` — тонкий класс на `SimpleEventHandler`, он проходит встроенную проверку MadelineProto (`Tools::validateEventHandlerClass`). Вся логика находится в `telegram_mtproto.class.php`.

## Примеры

```php
include_once(DIR_MODULES . 'telegram_mtproto/telegram_mtproto.class.php');
$tg = new telegram_mtproto();

$tg->sendMessageToAdmin('Сработал датчик протечки!');
$tg->sendImageToAll('/var/www/html/cms/cached/cam1.jpg', 'Камера 1');
$tg->sendAudioToUser($chat_id, '/music/song.mp3', '', 'Название', 'Исполнитель');
$tg->sendReaction($chat_id, $message_id, '👍');
$tg->forwardMessages($from_chat, $to_chat, [$message_id]);
$tg->pinMessage($chat_id, $message_id);

// любой метод полного API
$tg->api('messages.sendMessage', ['peer' => '@username', 'message' => 'Привет из MTProto']);
```

В коде события (тип «Текстовое сообщение»):

```php
if ($text == 'история') {
    $h = $this->api('messages.getHistory', ['peer' => $chat_id, 'limit' => 5]);
    foreach ($h['messages'] as $m) $this->sendMessage($chat_id, $m['message'] ?? '[медиа]');
    $skip = true;
}
```

Событие «Любое MTProto-обновление» (`$update`, `$update_type`):

```php
if ($update_type == 'updateUserStatus') {
    sg('Telegram.U' . $update['user_id'], $update['status']['_']);
}
```

### Переменные в коде событий

`$chat_id`, `$from_id`, `$message_id`, `$text`, `$username`, `$fullname`, `$user` (запись tgm_user), `$message` (сообщение MTProto), `$data` (то же в формате Bot API, для совместимости со старым кодом), `$update`, а также в зависимости от типа события: `$file_path`, `$sticker_id`, `$latitude`/`$longitude`, `$callback`, `$callback_id`, `$cbm`, `$poll_id`, `$option_ids`, `$edited`, `$update_type`, `$me`.

## Полный список команд модуля

### Как вызывать

- **В коде событий и команд модуля** используйте `$this->метод(...)`. Этот код выполняется внутри цикла, поэтому запрос уходит сразу и возвращает ответ Telegram.
- **В сценариях, методах объектов и других модулях** сначала создайте объект модуля:
  ```php
  include_once(DIR_MODULES . 'telegram_mtproto/telegram_mtproto.class.php');
  $tg = new telegram_mtproto();
  $tg->sendMessageToAdmin('Привет');
  ```
  Здесь запрос ставится в очередь (вкладка «Очередь»), а цикл выполняет его примерно за секунду. Вызов возвращает `['ok'=>true,'queued'=>ID]`.
- Методы с пометкой **«только в цикле»** что-то читают из Telegram, поэтому работают только в коде событий и команд. Вне цикла они возвращают `NULL`.

### Обозначения параметров

| Параметр | Что передавать |
|---|---|
| `$user_id` в методах `...ToUser` | ID пользователя Telegram **или** имя из вкладки «Пользователи». Пользователь должен быть заведён в модуле. |
| `$user_id`, `$peer`, `$chat` в остальных методах | Любой собеседник: числовой ID пользователя, ID группы (`-123456`), ID канала или супергруппы (`-100...`), `@username`, `'me'` (Избранное / свой аккаунт). Заводить его в модуле не нужно. |
| `$key` | Reply-клавиатура: массив строк кнопок, например `[['Свет','Шторы'],['Статус']]`. `NULL` — клавиатура из команд, доступных пользователю. Только для бота. |
| `$keyboard`, `$inline` | Inline-клавиатура: массив или JSON (`buildInlineKeyBoard(...)`). Только для бота. |
| `$silent` | `true` — без звука, `false` — со звуком, `NULL` — как указано в настройках пользователя. |
| `$flags` | Дополнительные параметры: `reply_to_message_id`, `disable_web_page_preview`, `protect_content`, `schedule_date` (unix-время, отложенная отправка). |
| `$parse_mode` | `'HTML'` (по умолчанию) или `'Markdown'`. |

### Текст

| Метод | Описание |
|---|---|
| `sendMessage($user_id, $message, $keyboard='', $parse_mode='HTML', $inline='', $silent=false, $flags=[])` | Отправить сообщение любому пользователю, в группу или канал. |
| `sendMessageToUser($user_id, $message, $key=NULL, $inline='', $silent=NULL, $flags=[])` | Отправить сообщение пользователю, заведённому в модуле. |
| `sendMessageToAdmin($message, $key=NULL, $inline='', $silent=NULL, $flags=[])` | Отправить всем пользователям с галочкой «Администратор». |
| `sendMessageToAll($message, $key=NULL, $inline='', $silent=NULL, $flags=[])` | Отправить всем пользователям модуля. |
| `sendMessageTo($where, $message, ...)` | Отправить пользователям по SQL-условию к `tgm_user`, например `"ADMIN=1 AND HISTORY=1"`. |
| `editMessage($user_id, $message_id, $text, $keyboard='', $parse_mode='HTML')` | Изменить текст сообщения (и inline-кнопки). |
| `editMessageCaption($user_id, $message_id, $caption, $keyboard='')` | Изменить подпись к медиа. |
| `deleteMessage($user_id, $message_id)` | Удалить сообщение (можно передать массив ID). |
| `sendAction($user_id, $action='typing')` | Показать статус: `typing`, `upload_photo`, `record_video`, `upload_video`, `record_voice`, `upload_voice`, `upload_document`, `find_location`, `choose_sticker`, `cancel`. |

### Фото, видео, файлы и прочие медиа

У каждого типа есть пять вариантов: `sendX($user_id, ...)` — кому угодно, `sendXTo($where, ...)` — по условию, `sendXToUser($user_id, ...)` — пользователю модуля, `sendXToAdmin(...)` — администраторам, `sendXToAll(...)` — всем.

| Тип | Метод (вариант ToUser) | Описание |
|---|---|---|
| Фото | `sendImageToUser($user_id, $path, $caption='', $key=NULL, $inline='', $silent=NULL)` | Фото с подписью. |
| Альбом | `sendAlbumToUser($user_id, [$path1,$path2,...], $caption='')` | До 10 фото одним сообщением. |
| Видео | `sendVideoToUser($user_id, $path, $caption='')` | Видео (mp4) с подписью. |
| Файл | `sendFileToUser($user_id, $path, $caption='')` | Любой файл документом, до 2 ГБ. |
| Аудио | `sendAudioToUser($user_id, $path, $caption='', $title='', $performer='')` | Музыка с названием и исполнителем. |
| Голосовое | `sendVoiceToUser($user_id, $path, $caption='')` | Голосовое сообщение (ogg/opus, mp3). |
| Стикер | `sendStickerToUser($user_id, $sticker)` | file_id стикера (только бот) или путь к .webp/.tgs. |
| Точка на карте | `sendLocationToUser($user_id, $lat, $lon)` | Геопозиция. |
| Место | `sendVenueToUser($user_id, $lat, $lon, $title, $address)` | Геопозиция с названием и адресом. |
| Кубик и т.п. | `sendDice($user_id, $emoji='🎲')` | Анимация: 🎲 🎯 🏀 ⚽ 🎰 🎳. |
| Опрос | `sendPoll($user_id, $question, ['Да','Нет'], $is_anonymous=false, $type='regular', $multiple=false, $correct=0)` | Опрос или викторина (`$type='quiz'`). |
| Замена фото | `editImage($user_id, $message_id, $path, $caption='')` | Заменить фото в уже отправленном сообщении. |

### Реакции, пересылка, закрепление

| Метод | Описание |
|---|---|
| `sendReaction($chat, $message_id, '👍', $big=false)` | Поставить реакцию на сообщение. |
| `forwardMessages($from_chat, $to_chat, [$id1,$id2], $drop_author=false, $silent=false)` | Переслать сообщения. `$drop_author=true` — без подписи «Переслано от». |
| `pinMessage($chat, $message_id, $unpin=false, $silent=false)` | Закрепить сообщение (`$unpin=true` — открепить). |
| `readHistory($chat, $max_id=0)` | Отметить чат прочитанным (только аккаунт). |
| `clearHistory($chat, $for_all=false)` | Очистить историю диалога (`true` — удалить и у собеседника). |

### Сторис

| Метод | Описание |
|---|---|
| `sendStory($peer, $file_path, $caption='', $period=86400, $pinned=true, $privacy='all')` | Опубликовать сторис из фото или видео. `$peer`: `'me'` — от своего аккаунта, `-100...` или `@channel` — в канал или группу. `$period` — время жизни в секундах: 21600, 43200, 86400, 172800 (кроме 86400 нужен Premium). `$pinned=true` — оставить в профиле после истечения. `$privacy`: `'all'`, `'contacts'`, `'close_friends'` (для каналов всегда `all`). |
| `deleteStories($peer, [$story_id,...])` | Удалить сторис. |
| `canSendStory($peer)` | Сколько сторис ещё можно опубликовать (только в цикле). |

Для публикации в канал нужны права администратора «Публикация историй». Обычный аккаунт может публиковать сторис и от своего имени. Ботам Telegram публиковать сторис не разрешает, поэтому нужен режим «Аккаунт».

### Модерация участников (бан, мут, кик, админы)

Работает в группах и каналах, где ваш бот или аккаунт — администратор с нужными правами. `$chat` — ID группы (`-100...` или `-123...`) или `@username`. `$user` — ID пользователя или `@username`.

| Метод | Описание |
|---|---|
| `banUser($chat, $user, $until=0, $delete_history=false)` | Забанить: удалить из чата без права вернуться. `$until` — unix-время окончания бана (`0` — навсегда, например `time()+86400` — на сутки). `$delete_history=true` — заодно удалить все его сообщения. |
| `unbanUser($chat, $user)` | Снять бан и все ограничения. |
| `kickUser($chat, $user)` | Выгнать из чата: пользователь сможет вернуться по ссылке. |
| `muteUser($chat, $user, $seconds=3600)` | Мут: запретить писать на `$seconds` секунд (`0` — навсегда). Только в супергруппах. |
| `unmuteUser($chat, $user)` | Снять мут. |
| `restrictUser($chat, $user, ['send_media'=>true, 'send_stickers'=>true], $until=0)` | Точечные запреты (`true` — запрещено): `send_messages`, `send_media`, `send_photos`, `send_videos`, `send_voices`, `send_docs`, `send_stickers`, `send_gifs`, `send_polls`, `embed_links`, `send_reactions`, `invite_users`, `pin_messages`, `change_info`. |
| `promoteUser($chat, $user, $rights=NULL, $rank='')` | Назначить администратором. `NULL` — стандартный модератор (удаление, баны, приглашения, закрепы). Можно передать свой набор прав: `['delete_messages'=>true,'ban_users'=>true]`. `$rank` — подпись админа. |
| `demoteUser($chat, $user)` | Снять права администратора. |
| `deleteUserMessages($chat, $user)` | Удалить все сообщения участника (супергруппа). |
| `inviteUsers($chat, [$user1, $user2])` | Добавить пользователей в группу или канал. |

В обычных (не супер) группах работают бан, кик, назначение и снятие админа. Мут и точечные ограничения Telegram даёт только в супергруппах: группа становится супергруппой, например, после включения публичной ссылки или истории для новых участников.

### Управление чатом и профилем

| Метод | Описание |
|---|---|
| `setChatTitle($chat, $title)` | Изменить название группы или канала. |
| `setChatDescription($chat, $about)` | Изменить описание. |
| `setChatPhoto($chat, $file_path)` | Сменить аватар группы или канала. |
| `setChatPermissions($chat, ['send_media'=>true])` | Права всех участников по умолчанию (`true` — запрещено). `[]` — разрешить всё. |
| `createInviteLink($chat, $expire=0, $limit=0, $title='', $request=false)` | Создать ссылку-приглашение: срок действия в секундах, лимит вступлений, вступление по заявке. |
| `joinChat($link)` | Вступить в канал или группу: `@username`, `https://t.me/+hash` или `t.me/joinchat/hash`. |
| `leaveChat($chat)` | Покинуть группу или канал. |
| `setProfile($first_name=NULL, $last_name=NULL, $about=NULL)` | Изменить имя и «о себе» своего аккаунта. Бот меняет профиль только через @BotFather. |

### Получение информации (только в цикле)

| Метод | Описание |
|---|---|
| `getMe()` | Свой аккаунт или бот. |
| `getPeerInfo($peer)` | Краткая информация о пользователе, группе или канале (тип, ID). |
| `getFullInfo($peer)` | Полная информация: «о себе», число участников, закреплённое сообщение и т.д. |
| `getChatMembers($chat)` | Участники группы или канала (`['participants'=>[...]]`). |
| `getHistory($peer, $limit=20, $offset_id=0)` | Последние сообщения чата или канала. |
| `searchMessages($peer, $query, $limit=20)` | Поиск сообщений по тексту. |
| `canSendStory($peer)` | Лимит сторис. |

### Клавиатуры и кнопки (только бот)

| Метод | Описание |
|---|---|
| `buildKeyBoard([['Кнопка 1','Кнопка 2'],['Кнопка 3']])` | Reply-клавиатура из массива строк. |
| `buildInlineKeyboardButton($text, $url='', $callback_data='')` | Одна inline-кнопка: со ссылкой или с callback-данными. |
| `buildInlineKeyBoard([[$btn1,$btn2],[$btn3]])` | Inline-клавиатура из кнопок. |
| `sendAnswerCallbackQuery($callback_id, $text, $show_alert=false)` | Ответ на нажатие inline-кнопки: всплывающее уведомление (`true` — окно с кнопкой OK). |

### Пользователи и команды модуля

| Метод | Описание |
|---|---|
| `getUsers($where)` | Пользователи модуля по SQL-условию (`''` — все). |
| `getUserName($chat_id)` | Имя пользователя модуля по его ID. |
| `execCommand($chat_id, $command)` | Выполнить команду модуля от имени пользователя. |

### Полное API Telegram

| Метод | Описание |
|---|---|
| `api('пространство.метод', [параметры], $log=false)` | Любой метод из [core.telegram.org/methods](https://core.telegram.org/methods). Параметры описаны в [документации MadelineProto](https://docs.madelineproto.xyz/API_docs/methods/). ID и `@username` в параметрах `peer`, `channel`, `user_id` подставляются автоматически, а пути к файлам загружаются сами. |
| `sendContent($content, $endpoint)` | Совместимость со старым модулем: массив в формате Bot API для `sendMessage`, `editMessageText`, `editMessageCaption`, `deleteMessage`, `answerCallbackQuery`, `sendChatAction`, `sendDice`, `sendLocation`. |

### Примеры

```php
// Утренняя сторис в канал умного дома
$tg->sendStory('@my_home_channel', '/var/www/html/cms/cached/cam_garden.jpg', 'Доброе утро! Сейчас ' . gg('Weather.Temp') . '°C', 86400, true);

// Код события «Текстовое сообщение»: модерация в своей супергруппе
if ($chat_id == -1001234567890 && preg_match('/казино|ставки/iu', $text)) {
    $this->deleteMessage($chat_id, $message_id);
    $this->muteUser($chat_id, $from_id, 3600);   // мут на час
    $this->sendMessage($chat_id, "Пользователь $fullname получил мут на 1 час");
    $skip = true;
}

// Команда «/ban» для администраторов: ответом на сообщение нарушителя
$reply_to = $message['reply_to']['reply_to_msg_id'] ?? 0;
if ($reply_to) {
    $orig = $this->api('channels.getMessages', ['channel' => $chat_id, 'id' => [$reply_to]]);
    $bad_user = $orig['messages'][0]['from_id'] ?? null;
    if ($bad_user) {
        $this->banUser($chat_id, $bad_user, 0, true);
        return 'Забанен';
    }
}

// Ссылка-приглашение на сутки и 1 вход
$link = $this->createInviteLink(-1001234567890, 86400, 1);
return $link['result']['link'] ?? 'ошибка';
```

## Переход со старого модуля telegram

Модули можно держать одновременно, но **не с одним и тем же токеном бота**: Telegram отдаёт обновления только одному получателю. Можно также создать для MTProto отдельного бота или войти аккаунтом.

Таблицы переименованы `tlg_*` → `tgm_*`. Чтобы перенести пользователей, команды и события:

```sql
INSERT INTO tgm_user SELECT * FROM tlg_user;
INSERT INTO tgm_cmd SELECT * FROM tlg_cmd;
INSERT INTO tgm_user_cmd SELECT * FROM tlg_user_cmd;
INSERT INTO tgm_event SELECT * FROM tlg_event;
```

(Сначала проверьте, что набор колонок совпадает: `SHOW COLUMNS FROM tlg_user` / `tgm_user`.)

В коде сценариев замените:

- `DIR_MODULES.'telegram/telegram.class.php'` → `DIR_MODULES.'telegram_mtproto/telegram_mtproto.class.php'`;
- `new telegram()` → `new telegram_mtproto()`;
- `$this->telegramBot->...` (прямые вызовы старой библиотеки Telegram.php) → методы модуля или `$this->api(...)`;
- file_id стикеров/файлов из Bot API работают в режиме бота; в режиме аккаунта отправляйте файл по пути.

Метод `sendContent($content, $endpoint)` сохранён и переводит основные методы Bot API в MTProto.

## Если цикл не запускается

1. Посмотрите лог цикла: «Система → X-Ray → Циклы» (вывод `cycle_telegram_mtproto`) и файл `cms/debmes/ДАТА/telegram_mtproto.log`. Ошибки библиотеки пишутся в `MadelineProto.log` в каталоге сессии (по умолчанию `cms/telegram_mtproto/`).
2. `PHP 8.2.4+ required` — циклы запускаются консольным PHP, указанным в `PATH_TO_PHP` в `config.php`. Проверьте его командой `php -v`: версия должна быть 8.2.4 или новее. Версия PHP веб-сервера тут не важна.
3. `vendor/autoload.php not found` — не установлены зависимости: `cd /var/www/html/modules/telegram_mtproto && composer install --no-dev`.
4. `API_ID_INVALID` — неверные api_id или api_hash. Берите их на https://my.telegram.org/apps; api_id состоит только из цифр.
5. `ACCESS_TOKEN_INVALID` или `BOT_TOKEN_INVALID` — неверный токен бота.
6. MadelineProto работает только на 64-битной системе. На 32-битной Raspberry Pi OS цикл не запустится.
7. Нужны расширения PHP: `mbstring`, `xml`, `json`, `gmp` (желательно), `curl`, `zip`. Установка: `sudo apt install php8.2-mbstring php8.2-xml php8.2-gmp php8.2-curl php8.2-zip`.

## Ограничения

- Reply- и inline-клавиатуры работают только у ботов; для аккаунта клавиатура не отправляется.
- Аккаунт должен быть вашим. Массовые рассылки и автоматизация от имени пользователя нарушают [правила Telegram](https://core.telegram.org/api/terms) и приводят к блокировке.
- На первом запуске MadelineProto скачивает и кеширует данные (несколько секунд — минута).
- Модуль проверен на синтаксис (PHP 8.5), обработчик прошёл `validateEventHandlerClass` на MadelineProto 8.24.2, логика очереди и формирования запросов проверена на заглушках. На живой установке MajorDoMo с реальным аккаунтом модуль не запускался, поэтому при первом запуске смотрите вкладку «Лог» и файл `cms/telegram_mtproto/MadelineProto.log`.

## Лицензия и авторство

Структура, шаблоны и логика команд/событий основаны на [majordomo-telegram](https://github.com/Anisan/majordomo-telegram) (Eraser, [@Eraser1981](https://t.me/Eraser1981)). Транспорт MTProto: [MadelineProto](https://github.com/danog/MadelineProto) (AGPL-3.0). Учтите лицензию AGPL, если будете распространять модуль вместе с библиотекой.
