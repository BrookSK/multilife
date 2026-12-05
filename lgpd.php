<?php

declare(strict_types=1);

/** LGPD: direitos do titular e como exercê-los (pública, sem login): /lgpd */

require_once __DIR__ . '/app/legal_pages.php';

$i = legal_info();
$c = h($i['company']);
legal_page_header('LGPD e seus direitos', 'lgpd');
?>
<p>A Lei Geral de Proteção de Dados (Lei nº 13.709/2018) garante a você, titular dos dados, uma série de direitos. Aqui explicamos quais são e como pedir à <strong><?= $c ?></strong>.</p>

<h2>Seus direitos (art. 18 da LGPD)</h2>
<ul>
  <li><strong>Confirmação e acesso:</strong> saber se tratamos seus dados e receber uma cópia;</li>
  <li><strong>Correção:</strong> corrigir dados incompletos, errados ou desatualizados;</li>
  <li><strong>Anonimização, bloqueio ou eliminação:</strong> de dados desnecessários, excessivos ou tratados em desacordo com a lei;</li>
  <li><strong>Portabilidade:</strong> receber seus dados para levar a outro fornecedor;</li>
  <li><strong>Eliminação:</strong> apagar os dados tratados com base no seu consentimento;</li>
  <li><strong>Informação sobre compartilhamento:</strong> saber com quem compartilhamos seus dados;</li>
  <li><strong>Revogação do consentimento</strong> e informação sobre as consequências de não consentir;</li>
  <li><strong>Revisão de decisões automatizadas</strong> que afetem seus interesses;</li>
  <li><strong>Reclamação</strong> à Autoridade Nacional de Proteção de Dados (ANPD).</li>
</ul>

<h2>Como fazer o pedido</h2>
<div class="lgBox">
  <p style="margin:0">Envie o pedido para <?= legal_contact_html($i) ?>, informando:</p>
  <ul style="margin-bottom:0">
    <li>seu nome completo e o telefone ou e-mail usado com a <?= $c ?>;</li>
    <li>qual direito quer exercer (por exemplo: acesso, correção ou exclusão);</li>
    <li>se for responsável legal por um paciente, o documento que comprove isso.</li>
  </ul>
</div>
<p>Para proteger seus dados, podemos pedir uma confirmação de identidade antes de atender. Respondemos em até 15 dias, prazo previsto no art. 19 da LGPD.</p>

<h2>Quando não é possível apagar tudo</h2>
<p>Alguns dados precisam ser guardados mesmo após o pedido de exclusão, como permite o art. 16 da LGPD: registros de atendimento em saúde, documentos fiscais, contratos e registros necessários para nos defender em processos. Nesses casos os dados ficam guardados só pelo prazo legal, com acesso restrito, e informamos o motivo na resposta ao seu pedido.</p>

<h2>Dados do Facebook e da Meta</h2>
<p>Se você removeu um aplicativo nosso nas configurações do Facebook e pediu a exclusão dos dados, veja o andamento em <a href="/exclusao-de-dados">Exclusão de dados</a> com o código de confirmação recebido.</p>
<?php
legal_page_footer();
