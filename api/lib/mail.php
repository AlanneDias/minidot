<?php
declare(strict_types=1);

/*
 * Envio de e-mail para confirmacao de conta e troca de senha.
 *
 * Com 'mail.enabled' => false (padrao), nada e enviado: contas nascem
 * confirmadas e a troca de senha e feita por um admin direto no banco.
 * Esse modo existe porque o dominio minidot.me nao tem MX configurado.
 *
 * Ao ligar, preencha host/port/user/password no config.php. O envio usa
 * SMTP com STARTTLS e AUTH LOGIN, sem dependencia externa.
 */

/**
 * Configuracao efetiva de e-mail.
 *
 * O banco (platform_settings, editavel em /admin/email) tem precedencia
 * sobre api/config.php, que vale como padrao de instalacao. Sem isso a tela
 * de admin nao serviria para nada: trocar o remetente exigiria editar
 * arquivo no servidor e refazer deploy.
 */
function mail_config(): array
{
    $arquivo = config('mail') ?: [];
    $out     = [];
    foreach (['enabled', 'from', 'host', 'port', 'user', 'password'] as $campo) {
        $doBanco      = setting('mail.' . $campo);
        $out[$campo]  = $doBanco === null ? ($arquivo[$campo] ?? null) : $doBanco;
    }
    return $out;
}

function mail_enabled(): bool
{
    $cfg = mail_config();
    // So considera ligado se houver servidor configurado -- marcar "enabled"
    // sem host faria toda tentativa de envio falhar no socket.
    return (bool) $cfg['enabled'] && trim((string) $cfg['host']) !== '';
}

function send_confirm_mail(string $email, string $token): void
{
    $url = rtrim((string) config('site_url'), '/') . '/painel/?confirm=' . urlencode($token);
    send_mail(
        $email,
        'Confirme seu acesso ao painel Minidot',
        "Ola!\n\nConfirme seu e-mail para acessar o painel:\n$url\n\n"
        . "O link expira em 24 horas. Se nao foi voce, ignore esta mensagem.\n"
    );
}

function send_reset_mail(string $email, string $token): void
{
    $url = rtrim((string) config('site_url'), '/') . '/painel/?reset=' . urlencode($token);
    send_mail(
        $email,
        'Trocar a senha do painel Minidot',
        "Ola!\n\nPara definir uma nova senha, acesse:\n$url\n\n"
        . "O link expira em 24 horas. Se nao foi voce, ignore esta mensagem.\n"
    );
}

/** Envia por SMTP. Falha de envio nao derruba a requisicao: so registra no log. */
function send_mail(string $to, string $subject, string $text): void
{
    if (!mail_enabled()) {
        return;
    }

    $cfg = mail_config();
    try {
        smtp_send(
            (string) $cfg['host'],
            (int) $cfg['port'],
            (string) $cfg['user'],
            (string) $cfg['password'],
            (string) $cfg['from'],
            $to,
            $subject,
            $text
        );
    } catch (Throwable $e) {
        error_log('[minidot-api] falha ao enviar e-mail para ' . $to . ': ' . $e->getMessage());
    }
}

/** Cliente SMTP minimo: EHLO, STARTTLS, AUTH LOGIN, MAIL/RCPT/DATA. */
function smtp_send(
    string $host,
    int $port,
    string $user,
    string $password,
    string $from,
    string $to,
    string $subject,
    string $text
): void {
    $fp = @stream_socket_client("tcp://$host:$port", $errno, $errstr, 15);
    if (!$fp) {
        throw new RuntimeException("conexao SMTP falhou: $errstr ($errno)");
    }
    stream_set_timeout($fp, 15);

    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) {
            $out .= $line;
            // Ultima linha da resposta: "250 texto" (sem hifen na 4a posicao).
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return $out;
    };
    $cmd = function (string $line, string $esperado) use ($fp, $read): string {
        fwrite($fp, $line . "\r\n");
        $resp = $read();
        if (strncmp($resp, $esperado, strlen($esperado)) !== 0) {
            throw new RuntimeException('SMTP respondeu ' . trim($resp) . ' para ' . explode(' ', $line)[0]);
        }
        return $resp;
    };

    $read();
    $cmd('EHLO minidot.me', '250');
    $cmd('STARTTLS', '220');
    if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
        throw new RuntimeException('STARTTLS falhou');
    }
    $cmd('EHLO minidot.me', '250');
    $cmd('AUTH LOGIN', '334');
    $cmd(base64_encode($user), '334');
    $cmd(base64_encode($password), '235');
    $cmd('MAIL FROM:<' . $from . '>', '250');
    $cmd('RCPT TO:<' . $to . '>', '250');
    $cmd('DATA', '354');

    $headers = implode("\r\n", [
        'From: Minidot <' . $from . '>',
        'To: <' . $to . '>',
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
    ]);
    // Dot-stuffing: linha iniciada por "." encerraria o DATA.
    $corpo = preg_replace('/^\./m', '..', str_replace("\n", "\r\n", $text));

    fwrite($fp, $headers . "\r\n\r\n" . $corpo . "\r\n.\r\n");
    $resp = $read();
    if (strncmp($resp, '250', 3) !== 0) {
        throw new RuntimeException('SMTP rejeitou a mensagem: ' . trim($resp));
    }

    fwrite($fp, "QUIT\r\n");
    fclose($fp);
}
