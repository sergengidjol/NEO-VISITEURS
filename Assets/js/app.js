/* NEO VISITEURS – comportements communs */
(function () {
  'use strict';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  window.NEO = { csrf };

  // Menu latéral mobile
  document.querySelectorAll('[data-toggle-sidebar]').forEach(b => b.addEventListener('click', () => document.getElementById('sidebar').classList.toggle('open')));

  // Tableaux DataTables (français)
  const fr = {
    processing: 'Traitement…', search: 'Rechercher :', lengthMenu: 'Afficher _MENU_ lignes', info: '_START_ à _END_ sur _TOTAL_',
    infoEmpty: '0 élément', infoFiltered: '(filtré de _MAX_)', loadingRecords: 'Chargement…', zeroRecords: 'Aucun résultat', emptyTable: 'Aucune donnée',
    paginate: { first: '«', previous: '‹', next: '›', last: '»' }
  };
  if (window.DataTable) {
    document.querySelectorAll('table.datatable').forEach(t => {
      if (t.querySelector('tbody tr td[colspan]')) return; // ligne « vide »
      new DataTable(t, { language: fr, pageLength: parseInt(t.dataset.pageLength || '25', 10), order: t.dataset.order ? JSON.parse(t.dataset.order) : [], autoWidth: false });
    });
  }

  // Confirmation des actions sensibles
  document.addEventListener('submit', e => {
    const f = e.target;
    if (!f.dataset.confirm || f.dataset.confirmed) return;
    e.preventDefault();
    Swal.fire({ title: 'Confirmation', text: f.dataset.confirm, icon: 'question', showCancelButton: true,
      confirmButtonText: 'Confirmer', cancelButtonText: 'Annuler', confirmButtonColor: '#8a3815' })
      .then(r => { if (r.isConfirmed) { f.dataset.confirmed = '1'; f.requestSubmit ? f.requestSubmit() : f.submit(); } });
  });

  // Empêche la double soumission
  document.addEventListener('submit', e => {
    if (e.defaultPrevented) return;
    const btn = e.target.querySelector('button[type="submit"], button:not([type])');
    if (btn) setTimeout(() => { btn.disabled = true; }, 0);
  });

  // Affichage conditionnel : data-show-when="champ=valeur1,valeur2"
  function applyConditional() {
    document.querySelectorAll('[data-show-when]').forEach(el => {
      const [name, values] = el.dataset.showWhen.split('=');
      const input = document.querySelector(`[name="${name}"]:checked`) || document.querySelector(`[name="${name}"]`);
      let v = input ? (input.type === 'checkbox' ? (input.checked ? '1' : '') : input.value) : '';
      el.classList.toggle('d-none', !values.split(',').includes(v));
    });
  }
  document.addEventListener('change', applyConditional);
  applyConditional();

  // Graphiques déclarés en data-attributes
  document.querySelectorAll('canvas[data-chart]').forEach(c => {
    const cfg = JSON.parse(c.dataset.chart);
    new Chart(c, cfg);
  });

  // Rafraîchissement automatique (écrans de supervision)
  const r = document.querySelector('[data-autorefresh]');
  if (r) setTimeout(() => location.reload(), parseInt(r.dataset.autorefresh, 10) * 1000);
})();
