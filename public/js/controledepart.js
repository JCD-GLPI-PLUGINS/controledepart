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
      form.dataset.cdLibre = maker || excluded ? '1' : '';
      const card = form.closest('[data-cd-carte]');
      if (card) {
         refreshEnd(card);
      }
   }

   /** Bas de la carte : si aucun de ses PC n'attend de validation, le bouton n'en parle pas. */
   function refreshEnd(card) {
      const asked = $all(card, '[data-cd-pc]').filter((block) => block.querySelector('[data-cd-type]'));
      const free = asked.length > 0 && asked.every((block) => block.dataset.cdLibre === '1');
      $all(card, '[data-cd-suite] [data-cd-validation]').forEach((element) => show(element, !free));
      $all(card, '[data-cd-suite] [data-cd-sans-validation]').forEach((element) => show(element, free));
   }

   function refreshPoint(point) {
      const fault = point.querySelector('input[value="defaut"]');
      const comment = point.querySelector('[data-cd-commentaire]');
      show(comment, fault.checked);
      // Dans une fenêtre de signature, un point sans réponse ne doit pas empêcher de signer : le serveur le dira.
      const card = point.closest('[data-cd-carte]');
      comment.required = fault.checked && (!card || isWorkshop(card));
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

   // ---- « Valider » attend que tous les PC désignés soient cochés, et qu'aucun défaut ne soit noté ----

   function refreshRequest(form) {
      const boxes = $all(form, '[data-cd-vu]');
      const left = boxes.filter((box) => !box.checked).length;
      const button = form.querySelector('button[type="submit"]');
      const text = form.querySelector('[data-cd-reste]');
      const wrong = $all(form, '[data-cd-obligatoire] input[value="defaut"]:checked').length > 0;
      if (button && text) {
         button.disabled = left > 0 || wrong;
         text.textContent = wrong ? 'Un défaut est noté : corriger le PC, ou le refuser.' : (left > 0 ? 'Cocher chaque PC regardé (reste ' + left + ').' : '');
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
      $all(root, '[data-cd-controle], [data-cd-pc]').forEach((block) => {
         if (block.querySelector('[data-cd-type]')) {
            refreshList(block);
         }
      });
      $all(root, '[data-cd-carte]').forEach(openCard);
      $all(root, '[data-cd-debut]').forEach(refreshStart);
      $all(root, '[data-cd-demande]').forEach(refreshRequest);
      $all(root, '[data-cd] [data-bs-toggle="tooltip"]').forEach((icon) => {
         if (window.bootstrap) {
            window.bootstrap.Tooltip.getOrCreateInstance(icon);
         }
      });
   }

   // ---- Carte posée dans une fenêtre de RP ou de Gestion ----

   const EVERY = 10000;   // relecture de l'état, en millisecondes
   const PATIENCE = 5000; // vérification avant l'envoi : au-delà, le serveur décidera seul

   const cardOf = (form) => form instanceof HTMLFormElement ? form.querySelector('[data-cd-carte]') : null;
   const isWorkshop = (card) => card.dataset.cdCarte === 'atelier';
   // Rechargé avec chaque fenêtre, le fichier garde la même mémoire : les écouteurs sont ceux du premier chargement.
   const again = window.ControleDepart ? window.ControleDepart.refaire : new WeakMap(); // carte => numéros à refaire
   const serials = new WeakMap(); // ligne « Matériel » => dernier numéro lu

   /** Lignes « Matériel » de RP dans cette fenêtre. */
   const lines = (form) => $all(form, '.rp-materiels-list .rp-materiel');
   function materials(form) {
      return lines(form).map((row) => {
         const value = (name) => { const input = row.querySelector('.rp-materiel-' + name); return input ? input.value.trim() : ''; };
         return { serial: value('serial'), marque: value('marque'), modele: value('modele'), avant: value('avant') };
      }).filter((line) => line.serial !== '');
   }

   const clean = (serial) => serial.replace(/\s+/g, '').toUpperCase();

   /** Deux caractères d'écart au plus : une faute de frappe corrigée, pas un autre PC. */
   function alike(a, b) {
      let row = Array.from({ length: b.length + 1 }, (_, i) => i);
      for (let i = 1; i <= a.length; i++) {
         const next = [i];
         for (let j = 1; j <= b.length; j++) {
            next.push(Math.min(row[j] + 1, next[j - 1] + 1, row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1)));
         }
         row = next;
      }
      return row[b.length] <= 2;
   }

   /** Numéros corrigés depuis la dernière lecture : nouveau => ancien, sur la même ligne. */
   function corrections(form) {
      const found = {};
      lines(form).forEach((row) => {
         const input = row.querySelector('.rp-materiel-serial');
         const now = input ? clean(input.value) : '';
         const before = serials.get(row);
         if (now !== '') {
            if (before && before !== now && alike(before, now)) {
               found[now] = before;
            }
            serials.set(row, now);
         }
      });
      return found;
   }

   /** Bons de cette fenêtre. Liste à cocher : seulement ceux qui sont cochés. */
   function notes(card) {
      const ids = JSON.parse(card.dataset.cdBons).map((note) => String(note.surveys_id));
      const boxes = $all(card.closest('form'), 'input[type="checkbox"][name="bl_ids[]"]');
      return boxes.length === 0 ? ids : boxes.filter((box) => box.checked && ids.includes(box.value)).map((box) => box.value);
   }

   const ENDED = 'Votre session GLPI a expiré. Se reconnecter dans un autre onglet, puis recommencer.';

   /** Le jeton de la session rouverte remplace celui de cette fenêtre. */
   function renew(form, token) {
      const meta = document.querySelector('meta[property="glpi:csrf_token"]');
      if (meta) {
         meta.setAttribute('content', token);
      }
      $all(form, 'input[name="_glpi_csrf_token"]').forEach((input) => { input.value = token; });
   }

   /** Rejeté : pas de réponse du serveur. `session` à vrai : il a répondu, mais il faut se reconnecter. */
   function call(card, action) {
      return action && card.cdSession
         ? send(card, '').then((answer) => answer.session ? answer : send(card, action))
         : send(card, action);
   }

   function send(card, action) {
      const form = card.closest('form');
      const data = action ? new FormData() : new URLSearchParams();
      const add = (name, value) => data.append(name, value);
      add('ticket', card.dataset.cdTicket);
      add('contexte', card.dataset.cdCarte);
      add('atelier', card.dataset.cdAtelier === '1' ? '1' : '');
      add('signature', card.dataset.cdSignature);
      notes(card).forEach((id) => add('bons[]', id));
      (again.get(card) || []).forEach((code) => add('refaire[]', code));
      const options = { method: action ? 'POST' : 'GET', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } };
      let url = card.dataset.cdUrl;
      if (action) {
         add('action', action);
         materials(form).forEach((line, i) => Object.keys(line).forEach((name) => add('materiels[' + i + '][' + name + ']', line[name])));
         new FormData(form).forEach((value, name) => { if (name.startsWith('cd_')) { add(name, value); } });
         const meta = document.querySelector('meta[property="glpi:csrf_token"]');
         options.headers['X-Glpi-Csrf-Token'] = meta ? meta.getAttribute('content') : '';
         options.body = data;
      } else {
         materials(form).forEach((line) => add('codes[]', line.serial));
         if (card.cdSession) {
            add('jeton', '1');
         }
         url += '?' + data.toString();
      }
      const stop = new AbortController();
      // Rapport d'atelier : aucune signature n'attend, mieux vaut la réponse. Il n'a pas de file hors ligne.
      const clock = setTimeout(() => stop.abort(), action === 'demander' || (action && isWorkshop(card)) ? 30000 : PATIENCE);
      options.signal = stop.signal;
      return fetch(url, options).then((response) => {
         if (response.status !== 401 && response.status !== 403) {
            return response.json();
         }
         // Une page de GLPI à la place d'une réponse de la carte : c'est lui qui refuse, pas une panne du réseau.
         return response.json().catch(() => ({})).then((answer) => answer && answer.ok !== undefined ? answer : { ok: false, session: true, message: ENDED });
      }).then((answer) => {
         if (answer.csrf) {
            renew(form, answer.csrf);
         }
         card.cdSession = answer.session === true;
         return answer;
      }).finally(() => clearTimeout(clock));
   }

   /** Ferme ou rouvre la signature sans toucher au tracé ni aux champs. */
   function lock(card, closed) {
      card.dataset.cdFerme = closed ? '1' : '0';
      if (card.dataset.cdSignature !== '1') {
         return;
      }
      const form = card.closest('form');
      const area = form.querySelector('.signature-card');
      if (area) {
         area.inert = closed;
         area.classList.toggle('opacity-50', closed);
      }
      $all(form, '#sig-submitBtn, [name="esign_remote"], #remote-start').forEach((button) => {
         if (closed && !button.disabled) {
            button.disabled = true;
            button.dataset.cdVerrou = '1';
            button.classList.add('opacity-50');
         } else if (!closed && button.dataset.cdVerrou) {
            button.disabled = false;
            delete button.dataset.cdVerrou;
            button.classList.remove('opacity-50');
         }
      });
   }

   /** L'état ou le numéro d'un PC a changé pendant la saisie : ce qui était déjà répondu est repris. */
   function carry(from, to) {
      const field = (input) => input.name.replace(/^cd_pc\[[^\]]*\]/, '');
      // Un même point existe dans plusieurs listes : chaque liste reprend les siennes.
      const list = (input) => { const group = input.closest('[data-cd-liste]'); return group ? group.dataset.cdListe : ''; };
      $all(from, '[name]').filter((old) => field(old) !== '[confirme]').forEach((old) => {
         const same = $all(to, '[name]').filter((input) => field(input) === field(old) && input.type === old.type && list(input) === list(old));
         if (old.type === 'radio' || old.type === 'checkbox') {
            same.filter((input) => input.value === old.value).forEach((input) => { input.checked = old.checked; });
         } else if (old.type !== 'hidden' && old.value !== '') {
            same.forEach((input) => { input.value = old.value; });
         }
      });
      $all(to, '[data-cd-point]').forEach(refreshPoint);
   }

   /** La page mobile a deux copies de la même fenêtre, l'une cachée : sans suffixe, un bouton répondrait dans l'autre. */
   function isolate(card, root) {
      card.cdSuffixe = card.cdSuffixe || '_carte' + (window.ControleDepart.cartes = (window.ControleDepart.cartes || 0) + 1);
      ['id', 'for', 'aria-labelledby'].forEach((name) => {
         $all(root, '[' + name + ']').forEach((element) => {
            const value = element.getAttribute(name);
            if (!value.endsWith(card.cdSuffixe)) {
               element.setAttribute(name, value + card.cdSuffixe);
            }
         });
      });
   }

   const codeOf = (block) => { const input = block.querySelector('input[type="hidden"][name$="[code]"]'); return input ? input.value : ''; };

   function apply(card, state, corrected) {
      const wasClosed = card.dataset.cdFerme === '1';
      card.classList.toggle('d-none', state.vide);
      lock(card, state.ferme);
      if (state.vide) {
         return;
      }
      const list = card.querySelector('[data-cd-pcs]');
      const known = {};
      $all(list, '[data-cd-pc]').forEach((block) => { known[block.dataset.cdPc] = block; });
      // PC retirés de la fenêtre, avec leurs réponses : reprises si le numéro revient, ou s'il a seulement été corrigé.
      card.cdRetires = card.cdRetires || {};
      const here = state.pcs.map((pc) => pc.cle);
      Object.keys(known).filter((key) => !here.includes(key)).forEach((key) => {
         if (codeOf(known[key]) !== '') {
            card.cdRetires[codeOf(known[key])] = known[key];
         }
         known[key].remove();
      });
      state.pcs.forEach((pc, i) => {
         let block = known[pc.cle];
         // Un PC qui n'a pas changé garde les réponses déjà cochées.
         if (!block || block.dataset.cdEmpreinte !== pc.empreinte) {
            const box = document.createElement('div');
            box.innerHTML = pc.html;
            const fresh = box.firstElementChild;
            isolate(card, fresh);
            const code = codeOf(fresh);
            const old = block || (code !== '' ? card.cdRetires[code] || card.cdRetires[(corrected || {})[code]] : null);
            if (old) {
               carry(old, fresh);
            }
            if (block) {
               block.replaceWith(fresh);
            }
            block = fresh;
            if (block.querySelector('[data-cd-type]')) {
               refreshList(block);
            }
         }
         // Déplacer un élément lui retire le curseur : seulement s'il n'est pas à sa place.
         if (list.children[i] !== block) {
            list.insertBefore(block, list.children[i] || null);
         }
      });
      if (card.cdSuite !== state.suite) {
         card.cdSuite = state.suite;
         const more = card.querySelector('[data-cd-suite]');
         const colleague = more.querySelector('[name="cd_collegue"]');
         const kept = colleague && colleague.checked;
         more.innerHTML = state.suite;
         if (kept && more.querySelector('[name="cd_collegue"]')) {
            more.querySelector('[name="cd_collegue"]').checked = true;
         }
      }
      refreshEnd(card);
      if (wasClosed !== state.ferme) {
         // Une phrase écrite avant ce changement ne dit plus la vérité.
         fault(card, '');
         say(card, state.ferme ? '' : 'Contrôle départ : la signature est ouverte.');
      }
   }

   const say = (card, text) => { card.querySelector('[data-cd-dit]').textContent = text; };

   function fault(card, text) {
      const zone = card.querySelector('[data-cd-erreur]');
      zone.querySelector('span').textContent = text;
      show(zone, text !== '');
      if (text !== '') {
         card.classList.remove('d-none');
         zone.scrollIntoView({ block: 'center' });
         zone.focus();
      }
   }

   function refreshCard(card) {
      const corrected = corrections(card.closest('form'));
      const ended = card.cdSession;
      return call(card, '').then((answer) => {
         if (answer.etat) {
            if (ended) {
               fault(card, '');
            }
            apply(card, answer.etat, corrected);
         } else if (answer.session && !ended) {
            fault(card, answer.message); // une seule fois : la personne écrit peut-être
         }
      }, () => { /* sans réseau : l'écran reste tel quel */ });
   }

   /** @returns {Promise<boolean|null>} vrai : fait ; null : refusé, la carte dit pourquoi ; faux : pas de réponse, ou panne */
   function ask(card, action, button) {
      if (button) {
         button.disabled = true;
      }
      return call(card, action).then((answer) => {
         if (answer.ok) {
            again.delete(card);
         }
         if (answer.etat) {
            apply(card, answer.etat);
         }
         fault(card, answer.ok ? '' : answer.message);
         if (answer.ok && answer.message) {
            say(card, answer.message);
         }
         return answer.ok === true ? true : (answer.panne ? false : null);
      }, () => {
         fault(card, 'Pas de réponse du serveur. Vérifier la connexion, puis recommencer.');
         return false;
      }).finally(() => { if (button) { button.disabled = false; } });
   }

   function openCard(card) {
      if (card.cdPret) {
         return;
      }
      card.cdPret = true;
      isolate(card, card);
      lock(card, card.dataset.cdFerme === '1');
      const form = card.closest('form');
      corrections(form);
      // La fenêtre s'ouvre sans attendre les PDF des bons : leurs numéros de série sont lus juste après. Un numéro déjà
      // scanné, dans une fenêtre qu'on rouvre, n'est pas encore connu du serveur.
      if (card.dataset.cdBons !== '[]' || materials(form).length > 0) {
         refreshCard(card);
      }
      // Session expirée : demander encore fermerait celle qui s'ouvre dans l'autre onglet. La carte attend le retour ici.
      const back = () => { if (card.cdSession && !document.hidden) { refreshCard(card); } };
      const events = ['focus', 'visibilitychange'];
      events.forEach((name) => window.addEventListener(name, back));
      const clock = setInterval(() => {
         if (!document.contains(card)) {
            clearInterval(clock);
            events.forEach((name) => window.removeEventListener(name, back));
         } else if (!card.cdSession && !document.hidden && card.offsetParent !== null && !isWorkshop(card) && !form.cdVerifie) {
            refreshCard(card);
         }
      }, EVERY);
   }

   /**
    * Vérifie avant l'envoi, sans quitter la fenêtre.
    *
    * @param {boolean} remote demande de signature à distance
    * @returns {Promise<boolean>} l'envoi peut partir
    */
   function check(card, remote) {
      if (card.dataset.cdFerme === '1') {
         fault(card, 'Signature fermée : le PC n\'est pas encore validé.');
         return refreshCard(card).then(() => false);
      }
      const waiting = card.querySelector('[data-cd-verifie]');
      show(waiting, true);
      say(card, 'Vérification en cours.');
      const answered = $all(card, '[data-cd-pc] input[type="radio"]:checked').some((input) => !input.closest('fieldset[disabled]'));
      const first = !isWorkshop(card) && answered ? ask(card, 'demander', null) : Promise.resolve(true);
      return first.then((saved) => {
         if (saved === null && card.cdSession) {
            return false; // la phrase est déjà dans la carte
         }
         if (saved === null && card.dataset.cdFerme !== '1' && !card.cdSansControle) {
            // La signature est libre, mais ces réponses ne sont pas enregistrées : la personne le sait avant d'envoyer.
            card.cdSansControle = true;
            fault(card, card.querySelector('[data-cd-erreur] span').textContent + ' Pour envoyer sans ce contrôle, appuyer de nouveau.');
            return false;
         }
         // Fenêtre sans signature : elle ne produit qu'un document, aucun PC ne part avec.
         if (!remote && !isWorkshop(card) && card.dataset.cdSignature !== '1') {
            return true;
         }
         // Une liste incomplète n'arrête pas deux fois une signature ouverte : seule la vérification qui suit le peut.
         if (card.dataset.cdFerme === '1') {
            return false;
         }
         return call(card, 'verifier').then((answer) => {
            if (answer.etat) {
               apply(card, answer.etat);
            }
            const pass = answer.ok === true || (answer.panne === true && !isWorkshop(card));
            fault(card, pass ? '' : answer.message);
            return pass;
         }, () => {
            if (isWorkshop(card)) {
               fault(card, 'Pas de réponse du serveur. Rien n\'est perdu : vérifier la connexion, puis recommencer.');
               return false;
            }
            return true; // sans réseau, l'envoi suit son chemin habituel : il attendra dans le navigateur
         });
      }).finally(() => { show(waiting, false); });
   }

   /** Le navigateur n'ouvre un nouvel onglet que juste après un geste : trop tard, l'envoi serait perdu. */
   function tooLate(form, button) {
      const target = (button && button.getAttribute('formtarget')) || form.target;
      return target === '_blank' && navigator.userActivation !== undefined && !navigator.userActivation.isActive;
   }

   /** Refus reçu après l'envoi : sa phrase dans la carte. La fenêtre, les champs et le tracé restent. @returns {boolean} affiché */
   function refuse(form, text) {
      const card  = cardOf(form);
      const modal = card ? card.closest('.modal') : null;
      if (!card || !card.isConnected || (modal && !modal.classList.contains('show'))) {
         return false;
      }
      const said = 'Rien n\'a été envoyé. ' + text;
      fault(card, said);
      // La signature a pu se fermer entre-temps : la carte relue efface ses phrases, celle-ci reste.
      refreshCard(card).then(() => fault(card, said));
      return true;
   }

   function rank(form) {
      $all(form, '[data-cd-rang]').forEach((input, i) => { input.value = i + 1; });
   }

   /** Réglages : retient que ce formulaire a changé, et dans quelle rubrique. */
   function changed(element) {
      const form = element.closest('[data-cd-ouvrir] form');
      const pane = element.closest('.tab-pane');
      if (form && pane) {
         form.cdModifie = (form.cdModifie || new Set()).add(document.getElementById(pane.getAttribute('aria-labelledby')).innerText.trim());
         window.setHasUnsavedChanges(true);
      }
   }

   /** Réglages : ouvre l'onglet qui contient cet élément. */
   function openTab(element) {
      const pane = element.closest('[data-cd-ouvrir] .tab-pane');
      if (pane && !pane.classList.contains('active')) {
         window.bootstrap.Tab.getOrCreateInstance(document.getElementById(pane.getAttribute('aria-labelledby'))).show();
      }
   }

   if (!window.ControleDepart) {
      // Sur `window`, avant tous les autres : la fenêtre ne se ferme pas et rien ne part avant la vérification.
      window.addEventListener('submit', (event) => {
         const form = event.target;
         const card = cardOf(form);
         if (!card || form.cdLaisse) {
            return;
         }
         if (form.cdPasse) {
            // Déjà vérifié, juste avant : ce second geste ouvre le document.
            form.cdPasse = false;
            return;
         }
         const button = event.submitter;
         event.preventDefault();
         event.stopImmediatePropagation();
         if (form.cdVerifie) {
            return;
         }
         form.cdVerifie = true;
         check(card, false).then((ok) => {
            if (ok && tooLate(form, button)) {
               form.cdPasse = true;
               fault(card, 'Le serveur a mis du temps à répondre. Rien n\'est perdu : appuyer de nouveau sur le bouton.');
            } else if (ok) {
               form.cdLaisse = true;
               try {
                  form.requestSubmit(button || undefined);
               } finally {
                  form.cdLaisse = false;
               }
            }
         }).finally(() => { form.cdVerifie = false; });
      }, true);
      // « Faire signer à distance » n'envoie pas le formulaire : son clic est retenu de la même façon.
      window.addEventListener('click', (event) => {
         const button = event.target instanceof Element ? event.target.closest('[name="esign_remote"]') : null;
         const card = button ? cardOf(button.form) : null;
         if (!card || button.cdLaisse) {
            return;
         }
         event.preventDefault();
         event.stopImmediatePropagation();
         const form = button.form;
         if (form.cdVerifie) {
            return;
         }
         form.cdVerifie = true;
         check(card, true).then((ok) => {
            if (ok) {
               button.cdLaisse = true;
               try {
                  button.click();
               } finally {
                  button.cdLaisse = false;
               }
            }
         }).finally(() => { form.cdVerifie = false; });
      }, true);
      // Un numéro scanné, corrigé ou retiré dans « Matériel » : la carte suit, une fois la saisie posée.
      let pause = 0;
      document.addEventListener('rp:materiels', (event) => {
         const form = event.target.closest('form');
         const card = cardOf(form);
         if (card) {
            form.cdPasse = false;
            clearTimeout(pause);
            pause = setTimeout(() => refreshCard(card), 500);
         }
      });
      document.addEventListener('click', (event) => {
         const button = event.target instanceof Element ? event.target.closest('[data-cd-carte] button') : null;
         if (!button) {
            return;
         }
         const card = button.closest('[data-cd-carte]');
         const codes = again.get(card) || new Set();
         if (button.dataset.cdRefaire) {
            codes.add(button.dataset.cdRefaire);
            again.set(card, codes);
            refreshCard(card);
         } else if (button.dataset.cdLaisser) {
            codes.delete(button.dataset.cdLaisser);
            refreshCard(card);
         } else if ('cdDemander' in button.dataset) {
            ask(card, 'demander', button);
         } else if ('cdSansMateriel' in button.dataset) {
            ask(card, 'sans_materiel', button);
         }
      });
      let touched = false; // dernier geste : souris ou doigt, sinon clavier
      window.addEventListener('pointerdown', () => { touched = true; }, true);
      window.addEventListener('keydown', () => { touched = false; }, true);
      document.addEventListener('change', (event) => {
         const target = event.target;
         if (target instanceof HTMLInputElement && target.name === 'bl_ids[]' && cardOf(target.form)) {
            refreshCard(cardOf(target.form));
            return;
         }
         if (!(target instanceof Element) || !target.closest('[data-cd]')) {
            return;
         }
         const point = target.closest('[data-cd-point]');
         if (point && target.type === 'radio') {
            const comment = refreshPoint(point);
            // Au clavier, les flèches passent par « Défaut » pour aller plus loin : le curseur reste sur le choix.
            if (comment && touched) {
               comment.focus();
            }
            const request = target.closest('[data-cd-demande]');
            if (request) {
               refreshRequest(request);
            }
         }
         const card = target.closest('[data-cd-carte]');
         if (card) {
            card.cdSansControle = false;
         }
         if (target.matches('[data-cd-type], [data-cd-sortie]')) {
            refreshList(target.closest('[data-cd-pc]') || target.form);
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
         if (['cdAjouter', 'cdRetirer', 'cdMonter', 'cdDescendre'].some((action) => action in button.dataset)) {
            changed(button);
         }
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
         } else if (button.dataset.cdProposer) {
            // Le client proposé est choisi dans la liste ; rien n'est enregistré avant « Sauvegarder ».
            const list = button.closest('form').querySelector('select[name="entities_id"]');
            $all(list, 'option').filter((option) => option.value === button.dataset.cdProposer).forEach((option) => option.remove());
            list.add(new Option(button.dataset.cdNom, button.dataset.cdProposer, true, true));
            window.jQuery(list).trigger('change');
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
         // Réglages : chaque formulaire part seul. Ce qui attend dans une autre rubrique serait perdu sans rien dire.
         const waiting = $all(document, '[data-cd-ouvrir] form').filter((other) => other !== form && other.cdModifie);
         const lost    = Array.from(new Set(waiting.flatMap((other) => Array.from(other.cdModifie))));
         if ((lost.length > 0 && !window.confirm('Pas encore sauvegardé : ' + lost.join(', ') + '. Continuer et perdre ces changements ?'))
            || (form.dataset.cdConfirmer && !window.confirm(form.dataset.cdConfirmer))) {
            event.preventDefault();
            if ($all(document, '[data-cd-ouvrir] form').some((other) => other.cdModifie)) {
               window.setHasUnsavedChanges(true); // GLPI croit la page envoyée.
            }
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
      // Par jQuery : les listes de GLPI n'annoncent leurs changements que par lui.
      window.jQuery(document).on('input change', '[data-cd-ouvrir] form', (event) => { changed(event.target); });
      document.addEventListener('shown.bs.tab', (event) => {
         // GLPI 11 vide tous les onglets de la page quand on change d'onglet principal : la rubrique ouverte revient.
         $all(document, '[data-cd-ouvrir] [role="tab"]').forEach((tab) => {
            const pane = document.getElementById(tab.getAttribute('aria-controls'));
            pane.classList.toggle('active', tab.classList.contains('active'));
            pane.classList.toggle('show', tab.classList.contains('active'));
         });
         if (event.target.closest('[data-cd-ouvrir]')) {
            const name = event.target.id.replace('cd_onglet_', '');
            document.querySelector('[data-cd-onglet]').value = name;
            history.replaceState(history.state, '', '#cd-' + name);
         }
      });
      // Un champ mal rempli dans une rubrique fermée : elle s'ouvre, sinon le navigateur bloque sans rien dire.
      let shown = false;
      document.addEventListener('invalid', (event) => {
         if (!shown && event.target.closest('[data-cd-ouvrir] .tab-pane')) {
            shown = true;
            setTimeout(() => { shown = false; });
            openTab(event.target);
         }
      }, true);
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

   window.ControleDepart = Object.assign(window.ControleDepart || {}, { init: init, refus: refuse, refaire: again });
   init(document);
   // Réglages : la rubrique d'où vient l'enregistrement se rouvre, et la liste avec (« #cd-mails », « #cd-liste-3 »).
   const page = document.querySelector('[data-cd-ouvrir]');
   if (page) {
      const wanted = page.dataset.cdOuvrir || (/^#cd-([a-z]+(-\d+)?)$/.exec(location.hash) || [])[1] || '';
      const card = document.getElementById('cd_rubrique_' + wanted) || document.getElementById('cd_' + wanted.replace('-', '_'));
      if (card) {
         openTab(card);
         if (!card.matches('.tab-pane')) {
            card.open = true;
            if (!page.dataset.cdOuvrir) { // Sinon un message ou une clé attend en haut de la page.
               card.style.scrollMarginTop = '75px';
               card.scrollIntoView();
            }
         }
      }
   }
}());
