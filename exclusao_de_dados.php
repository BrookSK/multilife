<?php

declare(strict_types=1);

/**
 * Exclusão de dados (pública, sem login): /exclusao-de-dados
 * - sem código: instruções de como pedir a exclusão (serve de "URL de instruções" da Meta);
 * - ?codigo=XXXX: andamento do pedido feito pelo Facebook (código devolvido por meta_exclusao_dados.php).
 */

require_once __DIR__ . '/app/legal_pages.php';

$i = legal_info();
$c = h($i['company']);
$code = strtoupper(trim((string)($_GET['codigo'] ?? ($_GET['id'] ?? ''))));
$row = null;
if ($code !== '' && preg_match('/^[A-Z0-9]{6,20}$/', $code)) {
    try {
        $row = legal_deletion_find($code);
    } catch (Throwable $e) {
        error_log('[LEGAL] status exclusão: ' . $e->getMessage());
    }
}
legal_page_header($code !== '' ? 'Andamento do pedido de exclusão' : 'Exclusão de dados', 'exclusao');

if ($code !== '') {
    if ($row === null) {
        echo '<div class="lgBox lgWarn"><strong>Código não encontrado:</strong> ' . h($code) . '. Confira o código recebido ou fale com ' . legal_contact_html($i) . '.</div>';
    } else {
        $done = (string)$row['status'] === 'concluida';
        echo '<div class="lgBox ' . ($done ? 'lgOk' : 'lgWarn') . '">';
        echo '<p style="margin:0"><strong>Código de confirmação:</strong> ' . h((string)$row['confirmation_code']) . '</p>';
        echo '<p style="margin:4px 0 0"><strong>Recebido em:</strong> ' . h(date('d/m/Y H:i', strtotime((string)$row['created_at']))) . '</p>';
        echo '<p style="margin:4px 0 0"><strong>Situação:</strong> ' . ($done ? 'Concluído' : 'Em andamento')
            . ($done && !empty($row['completed_at']) ? ' em ' . h(date('d/m/Y H:i', strtotime((string)$row['completed_at']))) : '') . '</p>';
        echo '</div>';
        echo '<p>' . h((string)($row['result_text'] ?? '')) . '</p>';
    }
    echo '<h2>Outros dados (WhatsApp, cadastro e atendimentos)</h2>';
    echo '<p>Este pedido feito pelo Facebook trata apenas dos dados recebidos do Facebook. Para pedir a exclusão de conversas do WhatsApp, cadastro ou outros dados, siga as instruções abaixo.</p>';
}
?>
<h2>Como pedir a exclusão dos seus dados</h2>
<p><strong>Pelo Facebook:</strong> acesse <em>Configurações e privacidade → Configurações → Apps e sites</em>, remova o aplicativo da <?= $c ?> e clique em <em>Enviar solicitação</em>. Você recebe um código de confirmação para acompanhar o pedido nesta página.</p>
<p><strong>Para qualquer outro dado</strong> (número de WhatsApp, conversas, cadastro de profissional ou paciente): envie o pedido para <?= legal_contact_html($i) ?>, com seu nome e o telefone ou e-mail usado com a <?= $c ?>. Respondemos em até 15 dias.</p>

<h2>O que é apagado e o que precisa ser guardado</h2>
<p>A <?= $c ?> não usa Login do Facebook e não guarda dados do seu perfil do Facebook ou Instagram. Os demais dados são eliminados quando não forem mais necessários. Ficam guardados apenas, pelo prazo legal e com acesso restrito, os dados que a lei obriga a manter ou que servem para nos defender em processos (art. 16 da LGPD), como registros de atendimento em saúde, documentos fiscais e contratos. Quando isso acontecer, informamos o motivo na resposta ao seu pedido.</p>

<p class="lgMuted">Veja também a <a href="/privacidade">Política de Privacidade</a> e <a href="/lgpd">LGPD e seus direitos</a>.</p>
<?php
legal_page_footer();
