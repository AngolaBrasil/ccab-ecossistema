/* Estrutura 360° → CRM da Câmara de Comércio Angola Brasil
   Quando a empresa conclui um diagnóstico (Express ou 360°), envia o resultado e os dados
   de quem respondeu para o receptor único do site (/api/lead.php), que manda o e-mail para
   contato@ e repassa ao CRM. Só envia se a pessoa deu a autorização LGPD no cadastro
   (company.consentAt) e nunca para a empresa fictícia da demonstração. */
(function () {
  var CHAVE = 'estrutura360:v1', ENVIADOS = 'e360:crm-enviados';
  var PILARES = {
    estrategia: 'Estratégia e Governança', financas: 'Finanças e Margens', clientes: 'Clientes e Vendas',
    marketing: 'Marketing e Marca', processos: 'Processos e Operações', pessoas: 'Pessoas e Liderança',
    tecnologia: 'Tecnologia e IA', riscos: 'Riscos e Conformidade', internacional: 'Internacionalização'
  };
  var NOMES = { express: 'Diagnóstico Express', completo: 'Diagnóstico 360°' };
  var orig;
  try { orig = Storage.prototype.setItem; } catch (e) { return; }

  function lerEnviados() { try { return JSON.parse(orig ? localStorage.getItem(ENVIADOS) || '[]' : '[]'); } catch (e) { return []; } }
  function marcar(id) { try { var l = lerEnviados(); l.push(id); orig.call(localStorage, ENVIADOS, JSON.stringify(l.slice(-200))); } catch (e) {} }
  var emEnvio = {};

  function enviar(c, a) {
    var scores = a.scores || {}, ord = Object.keys(scores).sort(function (x, y) { return scores[x] - scores[y]; });
    var nome = function (k) { return (PILARES[k] || k) + ' (' + scores[k] + ')'; };
    var corpo = {
      assunto: NOMES[a.type] || 'Diagnóstico', origem: 'Estrutura 360°', tipo: NOMES[a.type] || a.type,
      nome: c.responsavel || '', empresa: c.nome || '', email: c.email || '', whatsapp: c.whatsapp || '',
      pais: c.pais || '', cidade: c.cidade || '', segmento: c.segmento || '', site: c.site || '',
      colaboradores: c.colaboradores || '', faturamento: c.faturamento || '',
      nota_geral: a.overall, data_diagnostico: a.date || '',
      mensagem: 'Nota geral ' + a.overall + '/100. Prioridades: ' + ord.slice(0, 3).map(nome).join(', ') +
        '. Pontos fortes: ' + ord.slice(-2).reverse().map(nome).join(', ') + '.',
      pagina: location.href.split('#')[0] + '#' + (a.type === 'express' ? 'express' : 'completo')
    };
    Object.keys(scores).forEach(function (k) { corpo['nota_' + k] = scores[k]; });
    emEnvio[a.id] = true;
    fetch('/api/lead.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(corpo), keepalive: true })
      .then(function (r) { if (r.ok) marcar(a.id); })
      .catch(function () {})
      .then(function () { delete emEnvio[a.id]; });
  }

  function verificar(valor) {
    var s; try { s = JSON.parse(valor); } catch (e) { return; }
    var c = s && s.company;
    if (!c || c.demo || !c.consentAt || !c.email) return;
    var feitos = lerEnviados();
    (s.assessments || []).forEach(function (a) {
      if (!a || !a.id || !a.scores || feitos.indexOf(a.id) >= 0 || emEnvio[a.id]) return;
      if (a.date && c.createdAt && a.date < String(c.createdAt).slice(0, 10)) return; // diagnósticos anteriores ao cadastro
      enviar(c, a);
    });
  }

  Storage.prototype.setItem = function (k, v) {
    orig.apply(this, arguments);
    if (k === CHAVE && this === window.localStorage) { try { setTimeout(function () { verificar(v); }, 0); } catch (e) {} }
  };
  // Reenvia o que ficou pendente (por exemplo, sem internet na hora de concluir)
  try { var atual = localStorage.getItem(CHAVE); if (atual) setTimeout(function () { verificar(atual); }, 3000); } catch (e) {}
})();
