<?php

declare(strict_types=1);

/**
 * Janela "Por qual WhatsApp captar neste computador?" (captação pela extensão).
 * A escolha fica num cookie DESTE navegador, então o mesmo usuário pode usar um número em
 * cada computador. Quem lê a escolha é wa_ext_for_this_pc() (app/wa_extension.php).
 *
 * API JS: window.mlWaExt.open(escolhas, motivo, aoEscolher) e window.mlWaExt.load(callback)
 */
function wa_ext_picker_render(): void
{
    ?>
<script>
(function(){
  var COOKIE = <?= json_encode(WA_EXT_PC_COOKIE) ?>;

  function fmt(p){
    var m = /^55(\d{2})(\d{4,5})(\d{4})$/.exec(String(p || ''));
    return m ? '(' + m[1] + ') ' + m[2] + '-' + m[3] : String(p || '');
  }
  function remember(phone){
    document.cookie = COOKIE + '=' + encodeURIComponent(phone) + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }
  function el(tag, css, text){
    var e = document.createElement(tag);
    if (css) e.style.cssText = css;
    if (text != null) e.textContent = text;
    return e;
  }

  function open(data, reason, onPick){
    var old = document.getElementById('mlWaExtModal');
    if (old) old.remove();
    var wrap = el('div', 'position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:10000;display:flex;align-items:center;justify-content:center;padding:16px');
    wrap.id = 'mlWaExtModal';
    var box = el('div', 'background:#fff;border-radius:10px;max-width:480px;width:100%;max-height:90vh;overflow:auto;padding:20px;box-shadow:0 10px 30px rgba(0,0,0,.25);font-size:14px;line-height:1.5');
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.appendChild(el('div', 'font-weight:700;font-size:16px;margin-bottom:6px', 'Por qual WhatsApp captar neste computador?'));
    box.appendChild(el('div', 'margin-bottom:12px;color:hsl(var(--muted-foreground))',
      reason === 'offline' ? 'A extensão do número ' + fmt(data.phone) + ' está offline. Abra o WhatsApp Web com ela ligada, ou escolha outro número.'
        : 'Escolha o número que está no WhatsApp Web deste computador. Fica guardado neste navegador.'));

    var list = data.devices || [];
    var picked = '';
    list.forEach(function(d){ if (d.current) picked = d.phone; });
    if (!picked) list.forEach(function(d){ if (d.default) picked = d.phone; });

    var go = el('button', '', 'Usar este número');
    list.forEach(function(d){
      var row = el('label', 'display:flex;flex-direction:row;align-items:center;gap:10px;border:1px solid hsl(var(--border));border-radius:10px;padding:10px 12px;margin-bottom:8px;cursor:pointer');
      var r = el('input', 'width:18px;height:18px;flex:0 0 18px;margin:0');
      r.type = 'radio'; r.name = 'mlWaExtPhone'; r.value = d.phone; r.checked = d.phone === picked;
      r.addEventListener('change', function(){ picked = d.phone; go.disabled = false; });
      row.appendChild(r);
      row.appendChild(el('span', 'font-weight:700;flex:1', fmt(d.phone) + (d.default ? ' (padrão)' : '')));
      row.appendChild(el('span', 'font-size:12px;font-weight:700;color:' + (d.suspended ? '#991b1b' : (d.online ? '#166534' : '#475569')),
        d.suspended ? 'Suspenso' : (d.online ? 'Online' : 'Offline')));
      box.appendChild(row);
    });
    if (!list.length) box.appendChild(el('div', '', 'Nenhuma extensão falou com o sistema ainda.'));

    var actions = el('div', 'display:flex;gap:8px;justify-content:flex-end;margin-top:14px;flex-wrap:wrap');
    var cancel = el('button', '', 'Voltar');
    cancel.type = 'button'; cancel.className = 'btn';
    cancel.onclick = function(){ wrap.remove(); };
    go.type = 'button'; go.className = 'btn btnPrimary'; go.disabled = !picked;
    go.onclick = function(){ if (!picked) return; remember(picked); wrap.remove(); onPick(picked); };
    actions.appendChild(cancel); actions.appendChild(go);
    box.appendChild(actions);
    wrap.appendChild(box);
    wrap.addEventListener('click', function(e){ if (e.target === wrap) wrap.remove(); });
    document.body.appendChild(wrap);
    (go.disabled ? cancel : go).focus();
  }

  function load(cb){
    fetch('/wa_ext_escolha.php', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function(r){ return r.json(); })
      .then(function(j){ if (j && j.ok) cb(j); else alert((j && j.error) || 'Não foi possível listar as extensões.'); })
      .catch(function(){ alert('Não foi possível listar as extensões.'); });
  }

  window.mlWaExt = { open: open, load: load, fmt: fmt };
})();
</script>
<?php
}
