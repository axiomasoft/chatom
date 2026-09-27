<?php
declare(strict_types=1);
spl_autoload_register(function (string $c): void { $f = '/home/vostrikov/projects/packages/chatom/plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P04-design/code/packages/core/src/'.str_replace('\\', '/', substr($c, 7)).'.php'; if (is_file($f)) require $f; });
use Chatom\Actors\Data\ActorRef; use Chatom\Channels\Data\ChannelId; use Chatom\Errors\Exceptions\ChatomException; use Chatom\Errors\Enums\ErrorCode;
$r = ActorRef::parse('bot:a:1'); echo $r->type, '|', $r->id, '|', $r, PHP_EOL;
echo var_export(ActorRef::of('user', 1)->equals(ActorRef::parse('user:1')), true), PHP_EOL;
echo var_export(ActorRef::of('user', 1)->equals(ActorRef::of('bot', 1)), true), PHP_EOL;
foreach ([fn () => ActorRef::of('User', 1), fn () => ActorRef::of('user', ''), fn () => ActorRef::parse('nouser'), fn () => ChannelId::from(' 1')] as $f) {
  try { $f(); echo "NO THROW\n"; } catch (ChatomException $e) { echo $e->errorCode(), ' ', $e->category()->value, ' ', var_export($e->is(ErrorCode::InvalidCommand), true), ' ', json_encode($e->context()), ' ', $e->getMessage(), PHP_EOL; }
}
echo ChannelId::from(42), PHP_EOL;
try { new class('attachments.too_large', Chatom\Errors\Enums\ErrorCategory::TooLarge, 'x', ['api_key' => 'k']) extends ChatomException {}; } catch (InvalidArgumentException $e) { echo 'guard: ', $e->getMessage(), PHP_EOL; }
try { new class('Bad-Code', Chatom\Errors\Enums\ErrorCategory::TooLarge, 'x') extends ChatomException {}; } catch (InvalidArgumentException $e) { echo 'guard: ', $e->getMessage(), PHP_EOL; }
$ok = new class('attachments.too_large', Chatom\Errors\Enums\ErrorCategory::TooLarge, 'x', ['limit_bytes' => 10]) extends ChatomException {}; echo $ok->errorCode(), PHP_EOL;
