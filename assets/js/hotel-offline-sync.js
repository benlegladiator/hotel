/**
 * Alma Hotel — PWA & Full Offline Operations Engine v2.0
 * Prise en charge intégrale hors-ligne de toutes les actions quotidiennes :
 * Arrivées, Départs (Check-out), Sorties de Caisse / Dépenses, Ménage (1-clic), Prolongations (Sieste ➔ Nuitée).
 */

const HOTEL_DB_NAME = 'HotelOfflineDB';
const HOTEL_DB_VERSION = 2;

// -------------------------------------------------------------
// GESTION D'INDEXEDDB LOCAL (MULTI-ENTITÉS)
// -------------------------------------------------------------
function openHotelDB() {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(HOTEL_DB_NAME, HOTEL_DB_VERSION);
    req.onupgradeneeded = (e) => {
      const db = e.target.result;
      if (!db.objectStoreNames.contains('offline_checkins')) {
        db.createObjectStore('offline_checkins', { keyPath: 'id', autoIncrement: true });
      }
      if (!db.objectStoreNames.contains('offline_checkouts')) {
        db.createObjectStore('offline_checkouts', { keyPath: 'id', autoIncrement: true });
      }
      if (!db.objectStoreNames.contains('offline_depenses')) {
        db.createObjectStore('offline_depenses', { keyPath: 'id', autoIncrement: true });
      }
      if (!db.objectStoreNames.contains('offline_cleanings')) {
        db.createObjectStore('offline_cleanings', { keyPath: 'id', autoIncrement: true });
      }
      if (!db.objectStoreNames.contains('offline_bascules')) {
        db.createObjectStore('offline_bascules', { keyPath: 'id', autoIncrement: true });
      }
    };
    req.onsuccess = (e) => resolve(e.target.result);
    req.onerror = (e) => reject(e.target.error);
  });
}

// Helpers génériques IndexedDB
function dbAdd(storeName, data, refPrefix = 'HOTEL') {
  return new Promise(async (resolve) => {
    try {
      const db = await openHotelDB();
      const tx = db.transaction(storeName, 'readwrite');
      const store = tx.objectStore(storeName);
      data.saved_at = data.saved_at || new Date().toISOString();
      if (!data.reference) {
        data.reference = `${refPrefix}-${Date.now().toString().slice(-6)}`;
      }
      const req = store.add(data);
      req.onsuccess = (e) => {
        data.id = e.target.result;
        updateHotelNetworkIndicators();
        resolve(data);
      };
      req.onerror = () => resolve(false);
    } catch (err) {
      console.error(`[Hotel DB] Erreur ajout ${storeName}:`, err);
      resolve(false);
    }
  });
}

function dbGetAll(storeName) {
  return new Promise(async (resolve) => {
    try {
      const db = await openHotelDB();
      const tx = db.transaction(storeName, 'readonly');
      const req = tx.objectStore(storeName).getAll();
      req.onsuccess = () => resolve(req.result || []);
      req.onerror = () => resolve([]);
    } catch (e) {
      resolve([]);
    }
  });
}

function dbDelete(storeName, id) {
  return new Promise(async (resolve) => {
    try {
      const db = await openHotelDB();
      const tx = db.transaction(storeName, 'readwrite');
      tx.objectStore(storeName).delete(id);
      tx.oncomplete = () => {
        updateHotelNetworkIndicators();
        renderHotelOfflineModal();
        resolve(true);
      };
      tx.onerror = () => resolve(false);
    } catch (e) {
      resolve(false);
    }
  });
}

function dbClear(storeName) {
  return new Promise(async (resolve) => {
    try {
      const db = await openHotelDB();
      const tx = db.transaction(storeName, 'readwrite');
      tx.objectStore(storeName).clear();
      tx.oncomplete = () => {
        updateHotelNetworkIndicators();
        renderHotelOfflineModal();
        resolve(true);
      };
      tx.onerror = () => resolve(false);
    } catch (e) {
      resolve(false);
    }
  });
}

// 1. ARRIVÉES
const saveOfflineCheckin = (data) => dbAdd('offline_checkins', data, 'ARR-OFF');
const getOfflineCheckins = () => dbGetAll('offline_checkins');
const deleteOfflineCheckin = (id) => dbDelete('offline_checkins', id);

// 2. DÉPARTS / CHECKOUTS
const saveOfflineCheckout = (data) => dbAdd('offline_checkouts', data, 'DEP-OFF');
const getOfflineCheckouts = () => dbGetAll('offline_checkouts');
const deleteOfflineCheckout = (id) => dbDelete('offline_checkouts', id);

// 3. DÉPENSES / SORTIES DE CAISSE
const saveOfflineDepense = (data) => dbAdd('offline_depenses', data, 'DEPENSE-OFF');
const getOfflineDepenses = () => dbGetAll('offline_depenses');
const deleteOfflineDepense = (id) => dbDelete('offline_depenses', id);

// 4. MÉNAGE & NETTOYAGE 1-CLIC
const saveOfflineCleaning = (data) => dbAdd('offline_cleanings', data, 'CLEAN-OFF');
const getOfflineCleanings = () => dbGetAll('offline_cleanings');
const deleteOfflineCleaning = (id) => dbDelete('offline_cleanings', id);

// 5. BASCULES SIESTE ➔ NUITÉE
const saveOfflineBascule = (data) => dbAdd('offline_bascules', data, 'BASC-OFF');
const getOfflineBascules = () => dbGetAll('offline_bascules');
const deleteOfflineBascule = (id) => dbDelete('offline_bascules', id);

// Compteurs globaux
async function getAllOfflineCounts() {
  const [arr, dep, desp, cln, basc] = await Promise.all([
    getOfflineCheckins(),
    getOfflineCheckouts(),
    getOfflineDepenses(),
    getOfflineCleanings(),
    getOfflineBascules()
  ]);
  const total = arr.length + dep.length + desp.length + cln.length + basc.length;
  return {
    checkins: arr,
    checkouts: dep,
    depenses: desp,
    cleanings: cln,
    bascules: basc,
    totalCount: total
  };
}

// -------------------------------------------------------------
// GESTION DU STATUT DES CHAMBRES EN MÉMOIRE LOCALE
// Empêche les conflits / doublons de chambres hors-ligne
// -------------------------------------------------------------
function getRoomOverrides() {
  try {
    return JSON.parse(localStorage.getItem('hotel_offline_room_overrides') || '{}');
  } catch (e) {
    return {};
  }
}

function setRoomOverride(roomId, status, extra = {}) {
  if (!roomId) return;
  const overrides = getRoomOverrides();
  overrides[roomId] = {
    statut: status, // 'libre', 'occupee', 'nettoyage'
    updated_at: new Date().toISOString(),
    ...extra
  };
  localStorage.setItem('hotel_offline_room_overrides', JSON.stringify(overrides));
  applyRoomOverridesToDOM();
}

function clearAllRoomOverrides() {
  localStorage.removeItem('hotel_offline_room_overrides');
  applyRoomOverridesToDOM();
}

// Appliquer les statuts locaux dans l'interface (selects, badges, cartes)
function applyRoomOverridesToDOM() {
  const overrides = getRoomOverrides();
  if (!overrides || Object.keys(overrides).length === 0) return;

  // 1. Mettre à jour les sélecteurs de chambres (ex: express_checkin)
  document.querySelectorAll('select[name="id_chambre"], select#chambreSelect').forEach(select => {
    Array.from(select.options).forEach(opt => {
      const rid = opt.value;
      if (overrides[rid]) {
        const st = overrides[rid].statut;
        if (st === 'occupee') {
          opt.disabled = true;
          if (!opt.text.includes('(Occupée')) {
            opt.text = opt.text.replace(/\s*\(.*?\)$/, '') + ' — ⛔ Occupée (Hors-ligne)';
          }
        } else if (st === 'nettoyage') {
          opt.disabled = true;
          if (!opt.text.includes('(En nettoyage')) {
            opt.text = opt.text.replace(/\s*\(.*?\)$/, '') + ' — 🧹 En nettoyage (Hors-ligne)';
          }
        } else if (st === 'libre') {
          opt.disabled = false;
          opt.text = opt.text.replace(/—.*$/, '').trim();
        }
      }
    });
  });

  // 2. Mettre à jour les badges de statut de chambres sur les cartes / tableaux
  Object.keys(overrides).forEach(rid => {
    const item = overrides[rid];
    const roomEl = document.querySelector(`[data-chambre-id="${rid}"]`) || document.getElementById(`chambre-card-${rid}`);
    if (roomEl) {
      const badge = roomEl.querySelector('.badge, .status-badge, .badge-statut');
      if (badge) {
        if (item.statut === 'occupee') {
          badge.className = 'badge badge-occupee';
          badge.textContent = 'Occupée (Local)';
        } else if (item.statut === 'nettoyage') {
          badge.className = 'badge badge-reservee';
          badge.textContent = 'Nettoyage (Local)';
        } else if (item.statut === 'libre') {
          badge.className = 'badge badge-libre';
          badge.textContent = 'Libre / Prête';
        }
      }
    }
  });
}

// -------------------------------------------------------------
// ÉTAT DU RÉSEAU & MODE HORS-LIGNE FORCÉ
// -------------------------------------------------------------
function isHotelForcedOffline() {
  return localStorage.getItem('hotel_force_offline') === 'true';
}

function isHotelAppOffline() {
  return !navigator.onLine || isHotelForcedOffline();
}

function toggleHotelForceOffline(enabled) {
  localStorage.setItem('hotel_force_offline', enabled ? 'true' : 'false');
  updateHotelNetworkIndicators();
  renderHotelOfflineModal();

  if (enabled) {
    showHotelToast('🟠 Mode Hors-Ligne FORCÉ activé. Toutes les opérations (arrivées, départs, caisse, ménage) sont sécurisées en mémoire locale.', 'warning');
  } else {
    showHotelToast('🟢 Mode En Ligne activé. Connexion avec le serveur rétablie.', 'success');
    if (navigator.onLine) {
      syncHotelOfflineData();
    }
  }
}

// -------------------------------------------------------------
// INTERCEPTIONS GLOBALES EN MODE HORS-LIGNE
// Gère automatiquement tous les formulaires & clics sans réseau
// -------------------------------------------------------------
document.addEventListener('submit', async function (e) {
  const form = e.target;
  if (!form || !form.action) return;

  const action = form.action.toLowerCase();

  // A. INTERCEPTION DÉPART (CHECK-OUT)
  if (action.includes('process_checkout.php')) {
    if (isHotelAppOffline()) {
      e.preventDefault();
      e.stopPropagation();

      const idRes = form.querySelector('input[name="id_reservation"]')?.value || '';
      const idClient = form.querySelector('input[name="id_client"]')?.value || '';
      const montant = parseFloat(form.querySelector('input[name="montant_total"]')?.value || 0);

      // Trouver le contexte de la chambre et du client dans le DOM
      let clientNom = 'Client';
      let chambreNum = '';
      const row = form.closest('tr') || form.closest('.card') || form.parentElement;
      if (row) {
        const text = row.innerText;
        const chMatch = text.match(/Chambre\s*(\d+[A-Za-z]?)/i) || text.match(/Ch\.\s*(\d+[A-Za-z]?)/i);
        if (chMatch) chambreNum = chMatch[1];
      }

      const checkoutData = {
        id_reservation: parseInt(idRes) || 0,
        id_client: parseInt(idClient) || 0,
        montant_total: montant,
        chambre_numero: chambreNum,
        nom_client: clientNom,
        date_depart_reelle: new Date().toISOString()
      };

      const saved = await saveOfflineCheckout(checkoutData);
      if (saved) {
        // Mettre la chambre en statut 'nettoyage' localement
        if (chambreNum) {
          setRoomOverride(chambreNum, 'nettoyage');
        }
        showHotelToast(`🚪 Départ de la Chambre ${chambreNum || ''} validé hors-ligne ! Chambre passée en nettoyage.`, 'success');
        
        // Mettre à jour visuellement le bouton
        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) {
          submitBtn.disabled = true;
          submitBtn.innerHTML = '✔ Départ validé (Hors-Ligne)';
          submitBtn.style.background = '#059669';
        }

        // Proposer l'impression du reçu de départ
        printHotelOfflineCheckoutReceipt(saved);
        updateHotelNetworkIndicators();
        renderHotelOfflineModal();
      }
      return false;
    }
  }

  // B. INTERCEPTION SORTIE DE CAISSE / DÉPENSE
  if (action.includes('process_depense.php')) {
    if (isHotelAppOffline()) {
      e.preventDefault();
      e.stopPropagation();

      const libelle = form.querySelector('#libelle, input[name="libelle"]')?.value || '';
      const categorie = form.querySelector('#categorie, select[name="categorie"]')?.value || 'autre';
      const montant = parseFloat(form.querySelector('#montant, input[name="montant"]')?.value || 0);
      const dateSortie = form.querySelector('#date_sortie, input[name="date_sortie"]')?.value || new Date().toISOString().split('T')[0];
      const modePaiement = form.querySelector('#mode_paiement, select[name="mode_paiement"]')?.value || 'especes';
      const notes = form.querySelector('#notes, textarea[name="notes"]')?.value || '';
      const remettantSel = form.querySelector('#id_utilisateur_remettant, select[name="id_utilisateur_remettant"]');
      const remettantVal = remettantSel ? remettantSel.value : '';
      const remettantNom = (remettantSel && remettantSel.selectedIndex >= 0) ? remettantSel.options[remettantSel.selectedIndex].text.trim() : '';

      if (!libelle.trim() || montant <= 0) {
        alert("Veuillez renseigner le motif et un montant valide.");
        return false;
      }

      const depenseData = {
        libelle: libelle.trim(),
        categorie: categorie,
        montant: montant,
        date_sortie: dateSortie,
        mode_paiement: modePaiement,
        notes: notes.trim(),
        id_utilisateur_remettant: remettantVal,
        remettant_nom: remettantNom
      };

      const saved = await saveOfflineDepense(depenseData);
      if (saved) {
        showHotelToast(`💸 Sortie de caisse de ${formatHotelMoney(montant)} FCFA enregistrée hors-ligne ! Bon prêt à imprimer.`, 'success');
        printHotelOfflineDepenseReceipt(saved);
        form.reset();
        updateHotelNetworkIndicators();
        renderHotelOfflineModal();
      }
      return false;
    }
  }

  // C. INTERCEPTION BASCULE SIESTE ➔ NUITÉE
  if (action.includes('process_bascule_sieste.php')) {
    if (isHotelAppOffline()) {
      e.preventDefault();
      e.stopPropagation();

      const idRes = form.querySelector('input[name="id_reservation"]')?.value || '';
      const montantPaye = parseFloat(form.querySelector('#montantPaye, input[name="montant_paye"]')?.value || 0);
      const modePaiement = form.querySelector('select[name="mode_paiement"]')?.value || 'especes';

      const basculeData = {
        id_reservation: parseInt(idRes) || 0,
        montant_paye: montantPaye,
        mode_paiement: modePaiement,
        date_bascule: new Date().toISOString()
      };

      const saved = await saveOfflineBascule(basculeData);
      if (saved) {
        showHotelToast(`🌙 Prolongation Sieste ➔ Nuitée enregistrée hors-ligne ! Reliquat de ${formatHotelMoney(montantPaye)} FCFA encaissé.`, 'success');
        printHotelOfflineBasculeReceipt(saved);
        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) {
          submitBtn.disabled = true;
          submitBtn.innerHTML = '✔ Prolongation Validée (Hors-Ligne)';
        }
        updateHotelNetworkIndicators();
        renderHotelOfflineModal();
      }
      return false;
    }
  }
}, true);

// D. INTERCEPTION VALIDATION MÉNAGE 1-CLIC (quick_clean.php)
document.addEventListener('click', async function (e) {
  const link = e.target.closest('a[href*="quick_clean.php"], button[data-action="quick_clean"]');
  if (!link) return;

  if (isHotelAppOffline()) {
    e.preventDefault();
    e.stopPropagation();

    const href = link.getAttribute('href') || '';
    const urlParams = new URLSearchParams(href.split('?')[1] || '');
    const idChambre = urlParams.get('id_chambre') || link.getAttribute('data-chambre-id');

    if (!idChambre) {
      alert("Identifiant de la chambre non trouvé.");
      return false;
    }

    const cleaningData = {
      id_chambre: parseInt(idChambre),
      date_nettoyage: new Date().toISOString()
    };

    const saved = await saveOfflineCleaning(cleaningData);
    if (saved) {
      setRoomOverride(idChambre, 'libre');
      showHotelToast(`✨ Chambre N° ${idChambre} marquée comme nettoyée et prête en local !`, 'success');
      link.classList.remove('btn-primary');
      link.classList.add('btn-success');
      link.innerHTML = '✨ Prête (Hors-Ligne)';
      link.style.pointerEvents = 'none';
      updateHotelNetworkIndicators();
      renderHotelOfflineModal();
    }
    return false;
  }
}, true);

// -------------------------------------------------------------
// SYNCHRONISATION MULTI-ENTITÉS VERS LE SERVEUR
// -------------------------------------------------------------
let isHotelSyncing = false;

function getHotelSyncUrl() {
  const loc = window.location;
  const path = loc.pathname;
  if (path.includes('/modules/')) {
    const base = path.substring(0, path.indexOf('/modules/'));
    return `${loc.origin}${base}/modules/checkin_checkout/sync_offline.php`;
  }
  return 'modules/checkin_checkout/sync_offline.php';
}

async function syncHotelOfflineData() {
  if (isHotelForcedOffline()) return;
  if (!navigator.onLine) return;
  if (isHotelSyncing) return;

  const data = await getAllOfflineCounts();
  if (data.totalCount === 0) return;

  isHotelSyncing = true;
  const syncBtn = document.getElementById('hotelManualSyncBtn');
  if (syncBtn) {
    syncBtn.disabled = true;
    syncBtn.innerHTML = '🔄 Synchronisation en cours...';
  }

  showHotelToast(`🔄 Envoi de ${data.totalCount} opération(s) hors-ligne vers le serveur central...`, 'info');

  try {
    const syncUrl = getHotelSyncUrl();
    const payload = {
      checkins: data.checkins,
      checkouts: data.checkouts,
      depenses: data.depenses,
      cleanings: data.cleanings,
      bascules: data.bascules
    };

    const res = await fetch(syncUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });

    if (!res.ok) throw new Error('HTTP ' + res.status);

    const result = await res.json();
    if (result && result.success) {
      // 1. Suppression des arrivées synchronisées
      if (Array.isArray(result.synced_checkins)) {
        for (const sid of result.synced_checkins) await deleteOfflineCheckin(sid);
      }
      // 2. Suppression des départs
      if (Array.isArray(result.synced_checkouts)) {
        for (const sid of result.synced_checkouts) await deleteOfflineCheckout(sid);
      }
      // 3. Suppression des dépenses
      if (Array.isArray(result.synced_depenses)) {
        for (const sid of result.synced_depenses) await deleteOfflineDepense(sid);
      }
      // 4. Suppression des ménages
      if (Array.isArray(result.synced_cleanings)) {
        for (const sid of result.synced_cleanings) await deleteOfflineCleaning(sid);
      }
      // 5. Suppression des bascules
      if (Array.isArray(result.synced_bascules)) {
        for (const sid of result.synced_bascules) await deleteOfflineBascule(sid);
      }

      // Nettoyage des surcharges si tout est vidé
      const remaining = await getAllOfflineCounts();
      if (remaining.totalCount === 0) {
        clearAllRoomOverrides();
      }

      showHotelToast(`✅ Synchronisation terminée avec succès ! ${result.message || ''}`, 'success');
      await updateHotelNetworkIndicators();
      await renderHotelOfflineModal();
    } else {
      showHotelToast(`⚠️ Synchronisation partielle : ${result.message || 'Erreur inconnue'}`, 'warning');
    }
  } catch (err) {
    console.warn('[Hotel Sync] Échec de transmission:', err);
    showHotelToast('⚠️ Connexion instable avec le serveur. Vos opérations restent conservées en toute sécurité sur cet appareil.', 'warning');
  } finally {
    isHotelSyncing = false;
    if (syncBtn) {
      syncBtn.disabled = false;
      syncBtn.innerHTML = '⚡ Synchroniser Tout Maintenant';
    }
  }
}

async function triggerHotelManualSync() {
  if (!navigator.onLine) {
    alert("Impossible de synchroniser : Cet appareil est déconnecté du réseau ou sans accès Internet.");
    return;
  }
  if (isHotelForcedOffline()) {
    if (confirm("Le mode Hors-Ligne Forcé est actif. Désactiver pour synchroniser maintenant ?")) {
      toggleHotelForceOffline(false);
      return;
    }
    return;
  }
  const data = await getAllOfflineCounts();
  if (data.totalCount === 0) {
    showHotelToast('✅ Aucune opération en attente. Tout est déjà à jour sur le serveur central !', 'info');
    return;
  }
  await syncHotelOfflineData();
}

// -------------------------------------------------------------
// FORMATAGE ET INTERFACE DU MODAL ET TOPBAR
// -------------------------------------------------------------
function formatHotelMoney(num) {
  return (Math.round(num) || 0).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
}

async function updateHotelNetworkIndicators() {
  const data = await getAllOfflineCounts();
  const count = data.totalCount;
  const forced = isHotelForcedOffline();
  const online = navigator.onLine;

  const btn = document.getElementById('hotelNetStatusBtn');
  const dot = document.getElementById('hotelNetStatusDot');
  const txt = document.getElementById('hotelNetStatusText');
  const badge = document.getElementById('hotelNetPendingBadge');

  if (btn && dot && txt) {
    if (forced) {
      btn.style.background = '#fef3c7';
      btn.style.color = '#b45309';
      btn.style.borderColor = '#f59e0b';
      dot.style.background = '#d97706';
      txt.textContent = 'Hors-Ligne (Forcé)';
    } else if (!online) {
      btn.style.background = '#ffe4e6';
      btn.style.color = '#e11d48';
      btn.style.borderColor = '#f43f5e';
      dot.style.background = '#e11d48';
      txt.textContent = 'Hors-Ligne';
    } else {
      btn.style.background = '#ecfdf5';
      btn.style.color = '#047857';
      btn.style.borderColor = '#10b981';
      dot.style.background = '#10b981';
      txt.textContent = 'En ligne';
    }
  }

  if (badge) {
    if (count > 0) {
      badge.textContent = `${count} attente`;
      badge.style.display = 'inline-block';
    } else {
      badge.style.display = 'none';
    }
  }
}

async function renderHotelOfflineModal() {
  const data = await getAllOfflineCounts();
  const forced = isHotelForcedOffline();

  const switchEl = document.getElementById('hotelForceOfflineSwitch');
  if (switchEl) switchEl.checked = forced;

  // Calcul caisse espèces hors-ligne
  let cashIn = 0;
  let cashOut = 0;
  let totalGlobal = 0;

  // Arrivées
  data.checkins.forEach(it => {
    const paid = parseFloat(it.montant_paye) || 0;
    totalGlobal += paid;
    if ((it.mode_paiement || 'especes').toLowerCase() === 'especes') cashIn += paid;
  });

  // Bascules
  data.bascules.forEach(it => {
    const paid = parseFloat(it.montant_paye) || 0;
    totalGlobal += paid;
    if ((it.mode_paiement || 'especes').toLowerCase() === 'especes') cashIn += paid;
  });

  // Dépenses
  data.depenses.forEach(it => {
    const m = parseFloat(it.montant) || 0;
    if ((it.mode_paiement || 'especes').toLowerCase() === 'especes') cashOut += m;
  });

  const netCash = cashIn - cashOut;

  const cashEl = document.getElementById('hotelOfflineCashTotal');
  const countEl = document.getElementById('hotelOfflineCount');
  const globalEl = document.getElementById('hotelOfflineGlobalTotal');
  const depensesEl = document.getElementById('hotelOfflineDepensesTotal');

  if (cashEl) cashEl.textContent = `${formatHotelMoney(netCash)} FCFA`;
  if (countEl) countEl.textContent = data.totalCount;
  if (globalEl) globalEl.textContent = `${formatHotelMoney(totalGlobal)} FCFA`;
  if (depensesEl) depensesEl.textContent = `-${formatHotelMoney(cashOut)} FCFA`;

  // Rendu de la liste unifiée des opérations en attente
  const tbody = document.getElementById('hotelOfflineTableBody');
  const emptyBox = document.getElementById('hotelOfflineEmptyState');

  if (tbody) {
    tbody.innerHTML = '';
    if (data.totalCount === 0) {
      if (emptyBox) emptyBox.style.display = 'block';
    } else {
      if (emptyBox) emptyBox.style.display = 'none';

      // 1. Arrivées
      data.checkins.forEach(it => {
        const tr = document.createElement('tr');
        const dt = it.saved_at ? new Date(it.saved_at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '';
        tr.innerHTML = `
          <td><span style="color:#059669; font-weight:700;">⚡ Arrivée</span><div style="font-size:11px; color:#64748b;">${it.reference} (${dt})</div></td>
          <td><strong>${it.nom || ''} ${it.prenom || ''}</strong></td>
          <td>Chambre <strong>${it.numero_chambre || it.id_chambre}</strong></td>
          <td style="text-align:right; font-weight:700; color:#059669;">+${formatHotelMoney(it.montant_paye)} F</td>
          <td style="text-align:center;">
            <button class="btn btn-sm btn-outline" onclick='printHotelOfflineReceipt(${JSON.stringify(it).replace(/'/g, "&#39;")})' title="Imprimer le reçu" style="padding:4px 8px;">🖨️</button>
            <button class="btn btn-sm btn-outline" onclick="deleteOfflineCheckin(${it.id})" title="Supprimer" style="padding:4px 8px; color:#e11d48;">🗑️</button>
          </td>
        `;
        tbody.appendChild(tr);
      });

      // 2. Départs
      data.checkouts.forEach(it => {
        const tr = document.createElement('tr');
        const dt = it.saved_at ? new Date(it.saved_at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '';
        tr.innerHTML = `
          <td><span style="color:#4f46e5; font-weight:700;">🚪 Départ</span><div style="font-size:11px; color:#64748b;">${it.reference} (${dt})</div></td>
          <td>Réservation <strong>#${it.id_reservation}</strong></td>
          <td>Chambre <strong>${it.chambre_numero || '-'}</strong></td>
          <td style="text-align:right; font-weight:700; color:#4f46e5;">Clôturé</td>
          <td style="text-align:center;">
            <button class="btn btn-sm btn-outline" onclick='printHotelOfflineCheckoutReceipt(${JSON.stringify(it).replace(/'/g, "&#39;")})' title="Imprimer Bon Départ" style="padding:4px 8px;">🖨️</button>
            <button class="btn btn-sm btn-outline" onclick="deleteOfflineCheckout(${it.id})" title="Supprimer" style="padding:4px 8px; color:#e11d48;">🗑️</button>
          </td>
        `;
        tbody.appendChild(tr);
      });

      // 3. Dépenses
      data.depenses.forEach(it => {
        const tr = document.createElement('tr');
        const dt = it.saved_at ? new Date(it.saved_at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '';
        tr.innerHTML = `
          <td><span style="color:#e11d48; font-weight:700;">💸 Dépense</span><div style="font-size:11px; color:#64748b;">${it.reference} (${dt})</div></td>
          <td><strong>${it.libelle}</strong></td>
          <td><span class="badge" style="background:#fee2e2; color:#b91c1c; font-size:10px;">${it.categorie}</span></td>
          <td style="text-align:right; font-weight:700; color:#e11d48;">-${formatHotelMoney(it.montant)} F</td>
          <td style="text-align:center;">
            <button class="btn btn-sm btn-outline" onclick='printHotelOfflineDepenseReceipt(${JSON.stringify(it).replace(/'/g, "&#39;")})' title="Imprimer Bon Sortie" style="padding:4px 8px;">🖨️</button>
            <button class="btn btn-sm btn-outline" onclick="deleteOfflineDepense(${it.id})" title="Supprimer" style="padding:4px 8px; color:#e11d48;">🗑️</button>
          </td>
        `;
        tbody.appendChild(tr);
      });

      // 4. Bascules
      data.bascules.forEach(it => {
        const tr = document.createElement('tr');
        const dt = it.saved_at ? new Date(it.saved_at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '';
        tr.innerHTML = `
          <td><span style="color:#d97706; font-weight:700;">🌙 Bascule Nuit</span><div style="font-size:11px; color:#64748b;">${it.reference} (${dt})</div></td>
          <td>Réservation <strong>#${it.id_reservation}</strong></td>
          <td>Prolongation</td>
          <td style="text-align:right; font-weight:700; color:#059669;">+${formatHotelMoney(it.montant_paye)} F</td>
          <td style="text-align:center;">
            <button class="btn btn-sm btn-outline" onclick='printHotelOfflineBasculeReceipt(${JSON.stringify(it).replace(/'/g, "&#39;")})' title="Imprimer Reçu Reliquat" style="padding:4px 8px;">🖨️</button>
            <button class="btn btn-sm btn-outline" onclick="deleteOfflineBascule(${it.id})" title="Supprimer" style="padding:4px 8px; color:#e11d48;">🗑️</button>
          </td>
        `;
        tbody.appendChild(tr);
      });

      // 5. Ménages
      data.cleanings.forEach(it => {
        const tr = document.createElement('tr');
        const dt = it.saved_at ? new Date(it.saved_at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '';
        tr.innerHTML = `
          <td><span style="color:#0891b2; font-weight:700;">🧹 Nettoyage</span><div style="font-size:11px; color:#64748b;">${it.reference} (${dt})</div></td>
          <td>Validation 1-Clic</td>
          <td>Chambre <strong>${it.id_chambre}</strong></td>
          <td style="text-align:right; font-weight:700; color:#0891b2;">Prête</td>
          <td style="text-align:center;">
            <button class="btn btn-sm btn-outline" onclick="deleteOfflineCleaning(${it.id})" title="Supprimer" style="padding:4px 8px; color:#e11d48;">🗑️</button>
          </td>
        `;
        tbody.appendChild(tr);
      });
    }
  }
}

// -------------------------------------------------------------
// IMPRESSIONS THERMIQUES HORS-LIGNE (ARRIVÉE, DÉPART, DÉPENSE, BASCULE)
// -------------------------------------------------------------
function openThermalWindow(title, bodyHtml) {
  const htmlContent = `
    <!DOCTYPE html>
    <html lang="fr">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title>${title}</title>
      <style>
        @page { size: 80mm auto; margin: 4mm; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; font-size: 12px; margin: 0 auto; max-width: 340px; padding: 14px; color: #000; line-height: 1.35; background: #fff; }
        .no-print-bar { display: flex; gap: 8px; justify-content: center; margin-bottom: 12px; padding-bottom: 10px; border-bottom: 1px solid #e2e8f0; }
        .btn-p { background: #1e1b4b; color: #fff; border: none; padding: 8px 14px; border-radius: 6px; font-weight: 700; font-size: 12px; cursor: pointer; }
        .btn-c { background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 8px 12px; border-radius: 6px; font-weight: 600; font-size: 12px; cursor: pointer; }
        @media print {
          .no-print-bar { display: none !important; }
          body { padding: 0; max-width: none; }
        }
        .header { text-align: center; border-bottom: 2px dashed #000; padding-bottom: 10px; margin-bottom: 12px; }
        .hotel-name { font-size: 16px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px; }
        .hotel-sub { font-size: 10px; color: #444; margin-top: 2px; }
        .doc-title { font-size: 13px; font-weight: 800; margin-top: 6px; text-transform: uppercase; }
        .meta-line { display: flex; justify-content: space-between; margin-bottom: 5px; font-size: 11.5px; gap: 8px; }
        .table { width: 100%; border-collapse: collapse; margin: 10px 0; font-size: 11.5px; }
        .table th, .table td { text-align: left; padding: 5px 0; border-bottom: 1px dotted #888; }
        .total-box { border-top: 2px dashed #000; padding-top: 8px; margin-top: 8px; text-align: right; }
        .total-val { font-size: 16px; font-weight: 800; }
        .signatures { display: flex; justify-content: space-between; margin-top: 25px; padding-top: 10px; border-top: 1px dotted #888; font-size: 10.5px; }
        .footer { text-align: center; font-size: 10px; color: #555; margin-top: 18px; border-top: 1px dotted #888; padding-top: 8px; }
      </style>
    </head>
    <body>
      <div class="no-print-bar">
        <button type="button" class="btn-p" onclick="window.print()">🖨️ Imprimer le ticket</button>
        <button type="button" class="btn-c" onclick="window.close()">✕ Fermer</button>
      </div>
      <div class="header">
        <div class="hotel-name">ALMA HOTEL</div>
        <div class="hotel-sub">Messassi, Yaoundé — Tél : 670 94 97 39</div>
        <div class="doc-title">${title}</div>
      </div>
      ${bodyHtml}
    </body>
    </html>
  `;

  // Toujours imprimer via iframe caché si on est en mode PWA standalone ou si window.open est bloqué,
  // sinon ouvrir la fenêtre d'aperçu avec bouton Imprimer + déclenchement auto
  let win = null;
  try {
    win = window.open('', '_blank', 'width=420,height=650');
  } catch (e) {
    win = null;
  }

  if (win && !win.closed) {
    win.document.open();
    win.document.write(htmlContent);
    win.document.close();
    setTimeout(() => { try { win.focus(); win.print(); } catch(e) {} }, 300);
    return;
  }

  // Fallback iframe direct (fonctionne même si les pop-ups sont bloqués en PWA)
  let iframe = document.getElementById('hotelOfflinePrintFrame');
  if (iframe) iframe.remove();
  iframe = document.createElement('iframe');
  iframe.id = 'hotelOfflinePrintFrame';
  iframe.style.cssText = 'position:fixed; right:0; bottom:0; width:1px; height:1px; border:0; opacity:0; pointer-events:none;';
  document.body.appendChild(iframe);
  const doc = iframe.contentWindow.document;
  doc.open();
  doc.write(htmlContent);
  doc.close();
  setTimeout(() => {
    try {
      iframe.contentWindow.focus();
      iframe.contentWindow.print();
    } catch (e) {
      alert("Impossible de lancer l'impression automatique. Veuillez autoriser les pop-ups.");
    }
  }, 350);
}

function printHotelOfflineReceipt(c) {
  const dt = c.saved_at ? new Date(c.saved_at).toLocaleString('fr-FR') : new Date().toLocaleString('fr-FR');
  const stayText = (c.type_sejour === 'sieste') ? 'Sieste / Passage' : `${c.nb_nuits || 1} nuit(s)`;

  openThermalWindow(`REÇU D'ARRIVÉE — ${c.reference}`, `
    <div class="meta-line"><span>Réf :</span><strong>${c.reference} (Hors-Ligne)</strong></div>
    <div class="meta-line"><span>Date :</span><span>${dt}</span></div>
    <div class="meta-line"><span>Client :</span><strong>${c.nom} ${c.prenom}</strong></div>
    ${c.telephone ? `<div class="meta-line"><span>Tél :</span><span>${c.telephone}</span></div>` : ''}
    ${c.numero_piece ? `<div class="meta-line"><span>Pièce ID :</span><span>${c.type_piece || 'CNI'} ${c.numero_piece}</span></div>` : ''}
    <div class="meta-line"><span>Chambre :</span><strong>N° ${c.numero_chambre || c.id_chambre}</strong></div>
    <div class="meta-line"><span>Formule :</span><span>${stayText}</span></div>

    <table class="table">
      <thead><tr><th>Description</th><th style="text-align:right;">Montant</th></tr></thead>
      <tbody>
        <tr>
          <td>Séjour Ch. ${c.numero_chambre || c.id_chambre} (${stayText})</td>
          <td style="text-align:right;">${formatHotelMoney(c.montant_paye)} F</td>
        </tr>
      </tbody>
    </table>

    <div class="total-box">
      <div>Montant Encaissé (${c.mode_paiement || 'Espèces'}) :</div>
      <div class="total-val">${formatHotelMoney(c.montant_paye)} FCFA</div>
    </div>

    <div class="footer">
      <div>Merci de votre séjour à Alma Hotel !</div>
      <div>Enregistré sur terminal sécurisé hors-ligne.</div>
    </div>
  `);
}

function printHotelOfflineCheckoutReceipt(d) {
  const dt = new Date().toLocaleString('fr-FR');
  openThermalWindow(`BON DE DÉPART — ${d.reference}`, `
    <div class="meta-line"><span>Réf Départ :</span><strong>${d.reference}</strong></div>
    <div class="meta-line"><span>Date & Heure :</span><span>${dt}</span></div>
    <div class="meta-line"><span>Séjour :</span><strong>Réservation #${d.id_reservation}</strong></div>
    <div class="meta-line"><span>Chambre :</span><strong>N° ${d.chambre_numero || '-'}</strong></div>
    <div class="meta-line"><span>Statut Séjour :</span><span style="font-weight:bold; color:#059669;">✔ Clôturé & Réglé</span></div>

    <div class="total-box">
      <div>Total Séjour Clôturé :</div>
      <div class="total-val">${formatHotelMoney(d.montant_total)} FCFA</div>
    </div>

    <div class="signatures">
      <div>Signature Réceptionniste :<br><br>____________________</div>
      <div style="text-align:right;">Signature Client :<br><br>____________________</div>
    </div>

    <div class="footer">
      <div>Chambre libérée et transmise au service d'étages.</div>
      <div>Bon voyage et à très bientôt à Alma Hotel !</div>
    </div>
  `);
}

function printHotelOfflineDepenseReceipt(d) {
  const dt = new Date().toLocaleString('fr-FR');
  const isBossTransfer = (d.categorie === 'versement_patron');
  const docTitle = isBossTransfer ? `REÇU DÉCHARGE BOSS — ${d.reference}` : `BON DE DÉCAISSEMENT — ${d.reference}`;
  openThermalWindow(docTitle, `
    <div class="meta-line"><span>Réf Bon :</span><strong>${d.reference}</strong></div>
    <div class="meta-line"><span>Date Sortie :</span><span>${d.date_sortie} (${dt})</span></div>
    <div class="meta-line"><span>Catégorie :</span><strong style="text-transform:uppercase;">${isBossTransfer ? '👑 VERSEMENT BOSS' : d.categorie}</strong></div>
    ${d.remettant_nom ? `<div class="meta-line"><span>Source :</span><strong>${d.remettant_nom}</strong></div>` : ''}
    <div class="meta-line"><span>Motif :</span><strong>${d.libelle}</strong></div>
    ${d.notes ? `<div class="meta-line"><span>Détails :</span><span>${d.notes}</span></div>` : ''}

    <div class="total-box">
      <div>${isBossTransfer ? 'Montant Remis au Boss' : 'Montant Sorti'} (${d.mode_paiement || 'Espèces'}) :</div>
      <div class="total-val" style="color:#000;">${formatHotelMoney(d.montant)} FCFA</div>
    </div>

    <div class="signatures">
      <div>Le Caissier / Remettant :<br><br>____________________</div>
      <div style="text-align:right;">Le Bénéficiaire / Direction :<br><br>____________________</div>
    </div>

    <div class="footer">
      <div>Décharge officielle de sortie de caisse Alma Hotel (Hors-Ligne).</div>
    </div>
  `);
}

function printHotelOfflineBasculeReceipt(b) {
  const dt = new Date().toLocaleString('fr-FR');
  openThermalWindow(`REÇU PROLONGATION NUIT — ${b.reference}`, `
    <div class="meta-line"><span>Réf Prolongation :</span><strong>${b.reference}</strong></div>
    <div class="meta-line"><span>Date :</span><span>${dt}</span></div>
    <div class="meta-line"><span>Séjour concerné :</span><strong>Réservation #${b.id_reservation}</strong></div>
    <div class="meta-line"><span>Action :</span><strong>Prolongation Sieste ➔ Formule Nuitée</strong></div>

    <table class="table">
      <thead><tr><th>Description</th><th style="text-align:right;">Montant</th></tr></thead>
      <tbody>
        <tr>
          <td>Reliquat de conversion en nuitée jusqu'au lendemain 12h00</td>
          <td style="text-align:right;">${formatHotelMoney(b.montant_paye)} F</td>
        </tr>
      </tbody>
    </table>

    <div class="total-box">
      <div>Reliquat Encaissé (${b.mode_paiement || 'Espèces'}) :</div>
      <div class="total-val">${formatHotelMoney(b.montant_paye)} FCFA</div>
    </div>

    <div class="footer">
      <div>Votre chambre reste réservée jusqu'à demain midi. Bon repos !</div>
    </div>
  `);
}

async function printHotelOfflineJournal() {
  const data = await getAllOfflineCounts();
  const dt = new Date().toLocaleString('fr-FR');

  let especesIn = 0;
  let momoIn = 0;
  let especesOut = 0;
  let rowsHtml = '';

  data.checkins.forEach(it => {
    const p = parseFloat(it.montant_paye) || 0;
    const mp = (it.mode_paiement || 'especes').toLowerCase();
    if (mp === 'especes') especesIn += p; else if (mp === 'mobile') momoIn += p;
    rowsHtml += `<tr><td>⚡ Arrivée Ch.${it.numero_chambre || it.id_chambre} (${it.nom || ''})<br><small>${mp}</small></td><td style="text-align:right;">+${formatHotelMoney(p)} F</td></tr>`;
  });

  data.bascules.forEach(it => {
    const p = parseFloat(it.montant_paye) || 0;
    const mp = (it.mode_paiement || 'especes').toLowerCase();
    if (mp === 'especes') especesIn += p; else if (mp === 'mobile') momoIn += p;
    rowsHtml += `<tr><td>🌙 Bascule Rés.#${it.id_reservation}<br><small>${mp}</small></td><td style="text-align:right;">+${formatHotelMoney(p)} F</td></tr>`;
  });

  data.depenses.forEach(it => {
    const m = parseFloat(it.montant) || 0;
    const mp = (it.mode_paiement || 'especes').toLowerCase();
    if (mp === 'especes') especesOut += m;
    rowsHtml += `<tr><td>💸 ${it.libelle}<br><small>${it.categorie} (${mp})</small></td><td style="text-align:right;">-${formatHotelMoney(m)} F</td></tr>`;
  });

  if (!rowsHtml) {
    rowsHtml = `<tr><td colspan="2" style="text-align:center; padding:10px 0;">Aucune opération financière hors-ligne en attente.</td></tr>`;
  }

  const netEspeces = especesIn - especesOut;

  openThermalWindow('JOURNAL DE CAISSE HORS-LIGNE', `
    <div class="meta-line"><span>Édité le :</span><strong>${dt}</strong></div>
    <div class="meta-line"><span>Statut :</span><strong>HORS-LIGNE (En attente synchro)</strong></div>
    <div class="meta-line"><span>Opérations :</span><strong>${data.totalCount} enregistrée(s)</strong></div>

    <table class="table">
      <thead><tr><th>Opération</th><th style="text-align:right;">Montant</th></tr></thead>
      <tbody>${rowsHtml}</tbody>
    </table>

    <div class="total-box" style="text-align:left;">
      <div class="meta-line"><span>Entrées Espèces :</span><strong>+${formatHotelMoney(especesIn)} FCFA</strong></div>
      <div class="meta-line"><span>Sorties Espèces :</span><strong>-${formatHotelMoney(especesOut)} FCFA</strong></div>
      <div class="meta-line"><span>Mobile Money (OM/MoMo) :</span><strong>${formatHotelMoney(momoIn)} FCFA</strong></div>
      <div class="meta-line" style="border-top:1px dashed #000; padding-top:6px; margin-top:6px; font-size:14px;">
        <strong>💵 NET ESPÈCES TIROIR :</strong>
        <strong>${formatHotelMoney(netEspeces)} FCFA</strong>
      </div>
    </div>

    <div class="signatures">
      <div>Caissière :<br><br>____________________</div>
      <div style="text-align:right;">Direction / Boss :<br><br>____________________</div>
    </div>

    <div class="footer">
      <div>Ticket de caisse provisoire hors-ligne Alma Hotel.</div>
      <div>À synchroniser dès le retour de la connexion.</div>
    </div>
  `);
}

// -------------------------------------------------------------
// TOASTS DE NOTIFICATION
// -------------------------------------------------------------
function showHotelToast(msg, type = 'info') {
  let box = document.getElementById('hotelToastBox');
  if (!box) {
    box = document.createElement('div');
    box.id = 'hotelToastBox';
    box.style.cssText = 'position:fixed; bottom:20px; right:20px; z-index:99999; display:flex; flex-direction:column; gap:10px; max-width:380px; pointer-events:none;';
    document.body.appendChild(box);
  }
  const toast = document.createElement('div');
  const bg = type === 'success' ? '#047857' : (type === 'warning' ? '#b45309' : '#1e1b4b');
  toast.style.cssText = `background:${bg}; color:#ffffff; padding:12px 16px; border-radius:10px; font-size:13px; font-weight:600; box-shadow:0 8px 24px rgba(0,0,0,0.25); display:flex; justify-content:space-between; align-items:center; animation:hotelFade 0.3s ease-out; pointer-events:auto;`;
  toast.innerHTML = `<span>${msg}</span><button onclick="this.parentElement.remove()" style="background:none; border:none; color:#fff; font-size:16px; cursor:pointer; margin-left:12px;">✕</button>`;
  box.appendChild(toast);
  setTimeout(() => { toast.remove(); }, 6500);
}

// -------------------------------------------------------------
// ÉCOUTEURS D'ÉVÉNEMENTS RÉSEAU & CHARGEMENT
// -------------------------------------------------------------
window.addEventListener('online', () => {
  updateHotelNetworkIndicators();
  renderHotelOfflineModal();
  if (!isHotelForcedOffline()) {
    showHotelToast('🌐 Connexion Internet rétablie ! Lancement de la synchronisation automatique de vos opérations...', 'success');
    setTimeout(() => {
      syncHotelOfflineData();
    }, 1500);
  }
});

window.addEventListener('offline', () => {
  updateHotelNetworkIndicators();
  renderHotelOfflineModal();
  showHotelToast('🔴 Coupure réseau : Alma Hotel continue de fonctionner à 100% en mode Hors-Ligne automatique.', 'warning');
});

window.addEventListener('focus', () => {
  if (navigator.onLine && !isHotelForcedOffline()) {
    getAllOfflineCounts().then(data => {
      if (data.totalCount > 0 && !isHotelSyncing) {
        syncHotelOfflineData();
      }
    });
  }
});

document.addEventListener('DOMContentLoaded', () => {
  applyRoomOverridesToDOM();
  updateHotelNetworkIndicators();
  if (navigator.onLine && !isHotelForcedOffline()) {
    syncHotelOfflineData();
  }
});

// -------------------------------------------------------------
// INSTALLATION PWA
// -------------------------------------------------------------
let deferredHotelPwaPrompt = null;
let hotelPwaInstallCardShown = false;

function isHotelRunningStandalone() {
  return window.matchMedia('(display-mode: standalone)').matches ||
         window.navigator.standalone === true ||
         document.referrer.includes('android-app://');
}

function shouldShowHotelInstallPrompt() {
  if (isHotelRunningStandalone()) return false;
  if (localStorage.getItem('alma_pwa_installed') === 'true') return false;
  if (sessionStorage.getItem('hotel_pwa_dismissed') === 'true') return false;
  const path = window.location.pathname.toLowerCase();
  if (path.endsWith('login.php') || path.includes('/login.php')) return false;
  return true;
}

window.addEventListener('beforeinstallprompt', (e) => {
  e.preventDefault();
  deferredHotelPwaPrompt = e;
  if (shouldShowHotelInstallPrompt()) {
    setTimeout(showHotelAutoInstallPrompt, 1500);
  }
});

window.addEventListener('appinstalled', () => {
  localStorage.setItem('alma_pwa_installed', 'true');
  dismissHotelInstallPrompt();
  showHotelToast('🎉 Application Alma Hotel installée avec succès !', 'success');
});

function showHotelAutoInstallPrompt() {
  if (!shouldShowHotelInstallPrompt() || hotelPwaInstallCardShown) return;

  hotelPwaInstallCardShown = true;
  let card = document.getElementById('hotelAutoInstallPrompt');
  if (!card) {
    card = document.createElement('div');
    card.id = 'hotelAutoInstallPrompt';
    card.style.cssText = `
      position: fixed;
      bottom: calc(75px + env(safe-area-inset-bottom, 0px));
      right: 16px;
      left: 16px;
      max-width: 440px;
      margin: 0 auto;
      background: #ffffff;
      border-radius: 18px;
      box-shadow: 0 20px 45px rgba(15, 23, 42, 0.22), 0 0 0 1px rgba(15, 23, 42, 0.08);
      z-index: 1000005;
      padding: 16px 18px;
      font-family: inherit;
      animation: hotelSlideUp 0.35s ease-out;
    `;
    const baseUrl = window.HOTEL_BASE_URL || '';
    card.innerHTML = `
      <div style="display: flex; align-items: flex-start; gap: 14px; margin-bottom: 14px;">
        <img src="${baseUrl}/assets/img/pwa/alma-hotel-icon-192.png?v=20261119" alt="Alma Hotel" style="width: 44px; height: 44px; border-radius: 12px; object-fit: contain; background: #ffffff; padding: 2px; box-shadow: 0 4px 10px rgba(0,0,0,0.18); flex-shrink: 0;">
        <div style="flex: 1; min-width: 0;">
          <h4 style="margin: 0; font-size: 15px; font-weight: 800; color: #0f172a; line-height: 1.3;">Installer l'application Alma Hotel</h4>
          <p style="margin: 4px 0 0 0; font-size: 12.5px; color: #64748b; line-height: 1.4;">Accédez directement au système même sans connexion Internet et effectuez toutes vos opérations de caisse en local.</p>
        </div>
        <button onclick="dismissHotelInstallPrompt()" aria-label="Fermer" style="background: none; border: none; font-size: 20px; color: #94a3b8; cursor: pointer; padding: 2px 6px; line-height: 1;">✕</button>
      </div>
      <div id="hotelInstallActions" style="display: flex; gap: 10px;">
        <button onclick="triggerHotelPwaInstall()" style="flex: 1; background: #1e1b4b; color: #ffffff; border: none; border-radius: 10px; padding: 11px 16px; font-size: 13.5px; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; box-shadow: 0 4px 12px rgba(30,27,75,0.25);">
          <span>📲</span> <span>Installer l'application</span>
        </button>
        <button onclick="dismissHotelInstallPrompt()" style="background: #f1f5f9; color: #475569; border: none; border-radius: 10px; padding: 11px 16px; font-size: 13px; font-weight: 600; cursor: pointer;">
          Plus tard
        </button>
      </div>
      <div id="hotelInstallGuide" style="display: none; margin-top: 12px; padding: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; font-size: 12.5px; color: #334155; line-height: 1.5;"></div>
    `;
    document.body.appendChild(card);
  }
}

function triggerHotelPwaInstall() {
  if (deferredHotelPwaPrompt) {
    deferredHotelPwaPrompt.prompt();
    deferredHotelPwaPrompt.userChoice.then((choiceResult) => {
      if (choiceResult.outcome === 'accepted') {
        localStorage.setItem('alma_pwa_installed', 'true');
        showHotelToast('🎉 Application Alma Hotel installée avec succès !', 'success');
        dismissHotelInstallPrompt();
      }
      deferredHotelPwaPrompt = null;
    }).catch(() => {
      dismissHotelInstallPrompt();
    });
  } else {
    // Si pas d'événement automatique disponible (ex: iOS Safari ou Chrome desktop)
    const guide = document.getElementById('hotelInstallGuide');
    const actions = document.getElementById('hotelInstallActions');
    const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
    const isAndroid = /Android/.test(navigator.userAgent);

    if (guide && actions) {
      if (isIOS) {
        guide.innerHTML = `
          <strong>📱 Sur iPhone / iPad (Safari) :</strong><br>
          1. Appuyez sur le bouton de Partage <strong>⎋</strong> en bas de Safari.<br>
          2. Faites défiler et touchez <strong>« Sur l'écran d'accueil » ➕</strong>.<br>
          3. Validez : l'icône Alma Hotel apparaît sur votre téléphone.
        `;
      } else if (isAndroid) {
        guide.innerHTML = `
          <strong>📱 Sur Android (Chrome / Navigateur) :</strong><br>
          1. Appuyez sur le menu <strong>⋮</strong> (3 points en haut à droite).<br>
          2. Choisissez <strong>« Installer l'application »</strong> ou <strong>« Ajouter à l'écran d'accueil »</strong>.
        `;
      } else {
        guide.innerHTML = `
          <strong>💻 Sur votre Ordinateur (Chrome / Edge) :</strong><br>
          1. Cliquez sur l'icône <strong>📥 « Installer »</strong> tout à droite dans la barre d'adresse URL.<br>
          2. Ou ouvrez le menu <strong>⋮</strong> du navigateur > <strong>« Installer ALMA HOTEL »</strong>.
        `;
      }
      guide.style.display = 'block';
      actions.innerHTML = `
        <button onclick="confirmHotelInstalledManual()" style="flex: 1; background: #059669; color: #ffffff; border: none; border-radius: 10px; padding: 11px 16px; font-size: 13.5px; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px;">
          <span>✓</span> <span>C'est fait, application ajoutée</span>
        </button>
        <button onclick="dismissHotelInstallPrompt()" style="background: #f1f5f9; color: #475569; border: none; border-radius: 10px; padding: 11px 16px; font-size: 13px; font-weight: 600; cursor: pointer;">
          Fermer
        </button>
      `;
    }
  }
}

function confirmHotelInstalledManual() {
  localStorage.setItem('alma_pwa_installed', 'true');
  showHotelToast('✓ Application Alma Hotel enregistrée !', 'success');
  dismissHotelInstallPrompt();
}

function dismissHotelInstallPrompt() {
  sessionStorage.setItem('hotel_pwa_dismissed', 'true');
  const card = document.getElementById('hotelAutoInstallPrompt');
  if (card) card.remove();
}

// Enregistrement Service Worker
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    const baseUrl = window.HOTEL_BASE_URL || '';
    const swUrl = baseUrl ? (baseUrl + '/sw.js') : './sw.js';
    navigator.serviceWorker.register(swUrl)
      .then(reg => console.log('[Alma PWA v5] Service Worker actif, scope:', reg.scope))
      .catch(err => {
        navigator.serviceWorker.register('./sw.js')
          .then(reg => console.log('[Alma PWA v5] Service Worker fallback actif:', reg.scope))
          .catch(e => console.warn('[Alma PWA v5] Échec enregistrement SW:', e));
      });
  });
}
