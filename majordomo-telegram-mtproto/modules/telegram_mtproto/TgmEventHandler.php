<?php declare(strict_types=1);
/**
 * Обработчик обновлений MTProto для модуля telegram_mtproto.
 *
 * Класс намеренно «тонкий»: MadelineProto выполняет статический анализ файла
 * обработчика (запрещены sleep(), file_put_contents(), curl_exec() и т.п.),
 * поэтому вся логика MajorDoMo вынесена в telegram_mtproto.class.php.
 */

use danog\MadelineProto\EventHandler\Attributes\Cron;
use danog\MadelineProto\SimpleEventHandler;

final class TgmEventHandler extends SimpleEventHandler
{
    /** @var object|null Экземпляр модуля MajorDoMo (задаётся в cycle_telegram_mtproto.php) */
    public static $module = null;

    /** Ничего не сохраняем в сессию MadelineProto */
    public function __sleep(): array
    {
        return [];
    }

    /** Ошибки не рассылаем в Telegram — они пишутся в лог MajorDoMo */
    public function getReportPeers()
    {
        return [];
    }

    private function module(): ?object
    {
        $m = self::$module;
        if ($m !== null && $m->mtproto !== $this) {
            $m->attachApi($this);
        }
        return $m;
    }

    public function onStart(): void
    {
        $this->module()?->onMtprotoStart();
    }

    public function onUpdateNewMessage(array $update): void
    {
        $this->module()?->processUpdate($update);
    }

    public function onUpdateNewChannelMessage(array $update): void
    {
        $this->module()?->processUpdate($update);
    }

    public function onUpdateEditMessage(array $update): void
    {
        $this->module()?->processUpdate($update);
    }

    public function onUpdateEditChannelMessage(array $update): void
    {
        $this->module()?->processUpdate($update);
    }

    public function onUpdateBotCallbackQuery(array $update): void
    {
        $this->module()?->processUpdate($update);
    }

    public function onUpdateMessagePollVote(array $update): void
    {
        $this->module()?->processUpdate($update);
    }

    /** Все остальные типы обновлений — событие «MTProto update» (тип 12) */
    public function onAny(array $update): void
    {
        $this->module()?->processUpdate($update);
    }

    /** Очередь отправки, heartbeat, команды управления */
    #[Cron(period: 1.0)]
    public function tick(): void
    {
        $m = $this->module();
        if ($m === null) {
            return;
        }
        if ($m->processCycle() === -1) {
            $this->stop();
        }
    }
}
