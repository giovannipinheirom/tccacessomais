<?php
/**
 * E-mails com código de 6 dígitos usados pelo APP (api_app.php):
 * recuperação de senha e verificação em duas etapas.
 *
 * O envio em si é feito por enviar_email() do conexao.php (API do Resend, variáveis
 * RESEND_API_KEY e RESEND_FROM no Railway). Este arquivo só monta a mensagem.
 */

/** Indica se o envio de e-mail está configurado no servidor (RESEND_API_KEY). */
function email_configurado(): bool
{
    global $resend_api_key;
    return trim((string)$resend_api_key) !== '';
}

/** Envia o código por e-mail. Retorna true se o Resend aceitou o envio. */
function enviar_codigo_por_email(string $para, string $nome, string $codigo, string $motivo, int $minutosValidade): bool
{
    $primeiroNome = htmlspecialchars(explode(' ', trim($nome))[0] ?: 'tudo bem', ENT_QUOTES, 'UTF-8');
    $motivoSeguro = htmlspecialchars($motivo, ENT_QUOTES, 'UTF-8');
    $html = <<<HTML
<div style="background:#f8fafc;padding:32px 16px;font-family:Arial,Helvetica,sans-serif;color:#1e293b;">
  <div style="max-width:520px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:16px;padding:32px;">
    <h1 style="margin:0 0 8px;font-size:22px;color:#0f259e;">Acesso+</h1>
    <h2 style="margin:0 0 20px;font-size:18px;color:#0f172a;">Seu código de verificação</h2>
    <p style="margin:0 0 12px;line-height:1.5;">Olá, {$primeiroNome}!</p>
    <p style="margin:0 0 20px;line-height:1.5;">Use o código abaixo no aplicativo para {$motivoSeguro}:</p>
    <p style="margin:0 0 20px;text-align:center;font-size:32px;font-weight:bold;letter-spacing:8px;background:#eff6ff;color:#0f259e;border-radius:10px;padding:16px;">{$codigo}</p>
    <p style="margin:0 0 8px;font-size:13px;color:#64748b;line-height:1.5;">O código vale por {$minutosValidade} minutos.</p>
    <p style="margin:0;font-size:13px;color:#64748b;line-height:1.5;">Se você não fez este pedido, ignore este e-mail e troque sua senha no aplicativo.</p>
  </div>
</div>
HTML;
    $texto = "Olá!\n\nSeu código para $motivo no Acesso+ é: $codigo\n"
        . "Ele vale por $minutosValidade minutos.\n\nSe você não fez este pedido, ignore este e-mail.";
    return enviar_email($para, "Código Acesso+: $codigo", $html, $texto);
}
