/**
 * Contrôle départ : confort de saisie. Aucune règle ici, le serveur vérifie tout.
 *
 * Le fichier peut être chargé plusieurs fois (onglets de GLPI, fenêtre de RP) : les écouteurs ne sont posés qu'une fois,
 * init() se rejoue à chaque chargement.
 */
(function () {
   'use strict';

   const $all = (root, selector) => Array.from(root.querySelectorAll(selector));
   const show = (element, visible) => element.classList.toggle('d-none', !visible);

   // ---- Liste de points : celle du type d'appareil et du type de sortie choisis ----

   function refreshList(form) {
      const type = form.querySelector('[data-cd-type]').value;
      const exit = form.querySelector('[data-cd-sortie]').value;
      const maker = exit === 'envoi_constructeur';
      $all(form, '[data-cd-liste]').forEach((list) => {
         const active = !maker && type !== '' && list.dataset.cdListe.split(' ').includes(exit + ':' + type);
         show(list, active);
         // Un groupe désactivé n'est ni vérifié ni envoyé.
         list.disabled = !active;
      });
      const opened = form.querySelector('[data-cd-ouvert]');
      if (opened) {
         show(opened, !maker);
         $all(opened, 'input').forEach((input) => { input.disabled = maker; });
      }
      const excluded = !maker && type !== '' && (form.dataset.cdExclus || '').split(' ').includes(type);
      show(form.querySelector('[data-cd-attente]'), !maker && type === '');
      show(form.querySelector('[data-cd-constructeur]'), maker);
      show(form.querySelector('[data-cd-exclu]'), excluded);
      // Personne n'attend ce PC : le bouton ne parle pas de validation.
      $all(form, '[data-cd-validation]').forEach((button) => { show(button, !maker && !excluded); button.disabled = maker || excluded; });
      $all(form, '[data-cd-sans-validation]').forEach((button) => { show(button, maker || excluded); button.disabled = !maker && !excluded; });
   }

   function refreshPoint(point) {
      const fault = point.querySelector('input[value="defaut"]');
      const comment = point.querySelector('[data-cd-commentaire]');
      show(comment, fault.checked);
      comment.required = fault.checked;
      return fault.checked ? comment : null;
   }

   // ---- Première page : neuf ou SAV, avec ou sans numéro ----

   function refreshStart(form) {
      const origin = form.querySelector('input[name="origine"]:checked').value;
      $all(form, '[data-cd-si]').forEach((block) => show(block, block.dataset.cdSi === origin));
      const without = form.querySelector('[data-cd-sans-numero]').checked;
      const code = form.querySelector('input[name="code"]');
      code.disabled = without;
      code.required = !without;
   }

   // ---- Demande d'un lot : « Valider » attend que tous les PC désignés soient cochés ----

   function refreshRequest(form) {
      const boxes = $all(form, '[data-cd-vu]');
      const left = boxes.filter((box) => !box.checked).length;
      const button = form.querySelector('button[type="submit"]');
      const text = form.querySelector('[data-cd-reste]');
      if (button && text) {
         button.disabled = left > 0;
         text.textContent = left > 0 ? 'Cocher chaque PC regardé (reste ' + left + ').' : '';
      }
   }

   function refreshReason(form) {
      const choice = form.querySelector('input[name="motifs_id"]:checked');
      const text = form.querySelector('[data-cd-precision]');
      if (text) {
         text.required = !!choice && 'cdAvecTexte' in choice.dataset;
      }
   }

   function init(root) {
      $all(root, '[data-cd-controle]').forEach(refreshList);
      $all(root, '[data-cd-debut]').forEach(refreshStart);
      $all(root, '[data-cd-demande]').forEach(refreshRequest);
      $all(root, '[data-cd] [data-bs-toggle="tooltip"]').forEach((icon) => {
         if (window.bootstrap) {
            window.bootstrap.Tooltip.getOrCreateInstance(icon);
         }
      });
   }

   function rank(form) {
      $all(form, '[data-cd-rang]').forEach((input, i) => { input.value = i + 1; });
   }

   if (!window.ControleDepart) {
      document.addEventListener('change', (event) => {
         const target = event.target;
         if (!(target instanceof Element) || !target.closest('[data-cd]')) {
            return;
         }
         const point = target.closest('[data-cd-point]');
         if (point && target.type === 'radio') {
            const comment = refreshPoint(point);
            if (comment) {
               comment.focus();
            }
         }
         if (target.matches('[data-cd-type], [data-cd-sortie]')) {
            refreshList(target.form);
         }
         if (target.closest('[data-cd-debut]')) {
            refreshStart(target.closest('[data-cd-debut]'));
         }
         if (target.matches('[data-cd-vu]')) {
            refreshRequest(target.form);
         }
         if (target.name === 'motifs_id') {
            refreshReason(target.form);
         }
         if (target.dataset.cdMontre) {
            show(document.getElementById(target.dataset.cdMontre), target.checked);
         }
      });

      document.addEventListener('click', (event) => {
         const button = event.target instanceof Element ? event.target.closest('[data-cd] button') : null;
         if (!button) {
            return;
         }
         const row = button.closest('[data-cd-ligne]');
         if ('cdAjouter' in button.dataset) {
            const form = button.closest('form');
            const body = form.querySelector('tbody');
            const box = document.createElement('tbody');
            box.innerHTML = form.querySelector('template').innerHTML.replaceAll('__i__', 'n' + Date.now());
            const added = box.firstElementChild;
            body.append(added);
            added.querySelector('input[type="text"]').focus();
         } else if ('cdRetirer' in button.dataset && row) {
            row.remove();
         } else if ('cdMonter' in button.dataset && row.previousElementSibling) {
            row.previousElementSibling.before(row);
            button.focus();
         } else if ('cdDescendre' in button.dataset && row.nextElementSibling) {
            row.nextElementSibling.after(row);
            button.focus();
         } else if (button.dataset.cdCopier) {
            const input = document.getElementById(button.dataset.cdCopier);
            input.select();
            const done = () => { button.textContent = 'Copié'; };
            if (navigator.clipboard) {
               navigator.clipboard.writeText(input.value).then(done, () => { document.execCommand('copy'); done(); });
            } else {
               document.execCommand('copy');
               done();
            }
         }
      });

      document.addEventListener('submit', (event) => {
         const form = event.target;
         if (!form.closest('[data-cd]')) {
            return;
         }
         if (form.dataset.cdConfirmer && !window.confirm(form.dataset.cdConfirmer)) {
            event.preventDefault();
            return;
         }
         if ('cdRangs' in form.dataset) {
            rank(form);
         }
         if ('cdEnvoi' in form.dataset) {
            // Deux clics n'envoient pas deux fois. Réactivé si la page revient (bouton « Précédent »).
            if (form.dataset.cdParti) {
               event.preventDefault();
               return;
            }
            form.dataset.cdParti = '1';
         }
      });
      window.addEventListener('pageshow', () => {
         $all(document, '[data-cd-parti]').forEach((form) => { delete form.dataset.cdParti; });
      });
      // Une fenêtre s'ouvre : le premier champ est prêt pour la douchette.
      document.addEventListener('shown.bs.modal', (event) => {
         if (event.target.closest('[data-cd]')) {
            const field = event.target.querySelector('.modal-body input[type="text"], .modal-body input[type="number"], .modal-body textarea');
            if (field && !event.target.querySelector('.modal-body input[type="radio"]')) {
               field.focus();
            }
         }
      });
   }

   window.ControleDepart = { init: init };
   init(document);
}());
