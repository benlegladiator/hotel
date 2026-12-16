<?php
// ============================================================
// modules/comptabilite/journal.php — Journal Général de Caisse Alma Hotel (v3.0)
// Traçabilité unifiée et infaillible des Entrées, Dépenses et Versements Boss
// ============================================================

require_once '../../config/app.php';
require_once '../../config/db.php';
require_once '../../includes/functions.php';
require_once '../../includes/auth.php';

require_login();

// Filtres
$filtre_periode = $_GET['periode'] ?? 'aujourdhui';
$date_debut     = $_GET['date_debut'] ?? '';
$date_fin       = $_GET['date_fin'] ?? '';
$id_user        = (int)($_GET['id_user'] ?? 0);
$type_flux      = $_GET['type_flux'] ?? 'tous';
$mode_filtre    = $_GET['mode_paiement'] ?? 'tous';

// Calcul des dates selon la période
$today = date('Y-m-d');
if ($filtre_periode === 'aujourdhui') {
    $date_debut = $today;
    $date_fin   = $today;
} elseif ($filtre_periode === 'hier') {
    $date_debut = date('Y-m-d', strtotime('-1 day'));
    $date_fin   = $date_debut;
} elseif ($filtre_periode === 'semaine') {
    $date_debut = date('Y-m-d', strtotime('monday this week'));
    $date_fin   = date('Y-m-d', strtotime('sunday this week'));
} elseif ($filtre_periode === 'mois') {
    $date_debut = date('Y-m-01');
    $date_fin   = date('Y-m-t');
} else {
    if (empty($date_debut)) $date_debut = $today;
    if (empty($date_fin))   $date_fin   = $today;
}

// Requête principale sur la table centrale mouvements_caisse
$sql = "
    SELECT 
        m.id,
        m.type_mouvement,
        m.categorie,
        m.id_facture,
        m.id_reservation,
        m.id_sortie_caisse,
        m.libelle,
        m.montant,
        m.mode_paiement,
        m.reference_paiement,
        m.date_mouvement as date_op,
        m.created_at as date_heure,
        u.id as user_id,
        u.nom as user_nom,
        u.prenom as user_prenom,
        u.identifiant as user_login
    FROM mouvements_caisse m
    LEFT JOIN utilisateurs u ON m.id_utilisateur = u.id
    WHERE m.date_mouvement BETWEEN ? AND ?
";
$params = [$date_debut, $date_fin];

if ($id_user > 0) {
    $sql .= " AND m.id_utilisateur = ?";
    $params[] = $id_user;
}
if ($type_flux === 'entrees') {
    $sql .= " AND m.type_mouvement = 'entree'";
} elseif ($type_flux === 'sorties') {
    $sql .= " AND m.type_mouvement = 'sortie' AND m.categorie != 'versement_patron'";
} elseif ($type_flux === 'versements_boss') {
    $sql .= " AND m.categorie = 'versement_patron'";
}

if ($mode_filtre !== 'tous' && in_array($mode_filtre, ['especes', 'mobile', 'carte', 'autre'])) {
    $sql .= " AND m.mode_paiement = ?";
    $params[] = $mode_filtre;
}

$sql .= " ORDER BY m.created_at DESC, m.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$mouvements = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Décomposition financière précise
$total_entrees_especes = 0;
$total_entrees_momo    = 0;
$total_entrees_carte   = 0;

$total_sorties_especes = 0;
$total_sorties_momo    = 0;

$total_verse_boss      = 0;
$nb_entrees = 0;
$nb_sorties = 0;

foreach ($mouvements as $m) {
    $montant = (float)$m['montant'];
    $mode    = $m['mode_paiement'] ?: 'especes';

    if ($m['type_mouvement'] === 'entree') {
        $nb_entrees++;
        if ($mode === 'especes') $total_entrees_especes += $montant;
        elseif ($mode === 'mobile') $total_entrees_momo += $montant;
        else $total_entrees_carte += $montant;
    } else {
        $nb_sorties++;
        if ($m['categorie'] === 'versement_patron') {
            $total_verse_boss += $montant;
        } else {
            if ($mode === 'especes') $total_sorties_especes += $montant;
            elseif ($mode === 'mobile') $total_sorties_momo += $montant;
        }
    }
}

$total_recettes_global = $total_entrees_especes + $total_entrees_momo + $total_entrees_carte;
$total_depenses_global = $total_sorties_especes + $total_sorties_momo;

// Le montant physique en tiroir-caisse (Espèces)
$solde_especes_tiroir  = max(0, $total_entrees_especes - $total_sorties_especes - $total_verse_boss);
$solde_momo_net        = $total_entrees_momo - $total_sorties_momo;
// Le Chiffre Net Total = Recettes - Charges réelles (les versements au Boss sont des transferts internes, pas des pertes)
$solde_global_net      = $total_recettes_global - $total_depenses_global;

// Liste des employés pour le filtre
$employes = $pdo->query("SELECT id, nom, prenom FROM utilisateurs WHERE actif = 1 ORDER BY nom ASC")->fetchAll();

$page_title = "Journal de Caisse & Traçabilité";
require_once '../../includes/header.php';
?>

<div style="max-width: 1240px; margin: 0 auto;">
    
    <!-- ── Bouton Retour au Tableau de Bord ── -->
    <div>
        <a href="<?= BASE_URL ?>/dashboard.php" class="btn-page-back">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="19" y1="12" x2="5" y2="12"></line>
                <polyline points="12 19 5 12 12 5"></polyline>
            </svg>
            <span>← Retour au Tableau de bord</span>
        </a>
    </div>

    <!-- ── En-tête Titre & Actions ── -->
    <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 16px; margin-bottom: 24px;" class="page-header">
        <div>
            <h1 style="font-size: 22px; font-weight: 800; color: var(--text-primary); margin: 0; line-height: 1.25; word-break: break-word;">
                📊 Journal Général de Caisse & Traçabilité
            </h1>
            <p style="color: var(--text-secondary); margin-top: 6px; font-size: 13.5px;">
                Mouvements de trésorerie réels du 
                <strong><?= format_date($date_debut) ?></strong> au <strong><?= format_date($date_fin) ?></strong>.
            </p>
        </div>
        <div style="display: flex; gap: 10px; flex-wrap: wrap;" class="page-header-actions">
            <a href="print_journal.php?periode=<?= urlencode($filtre_periode) ?>&date_debut=<?= urlencode($date_debut) ?>&date_fin=<?= urlencode($date_fin) ?>&id_user=<?= $id_user ?>&type_flux=<?= urlencode($type_flux) ?>&mode_paiement=<?= urlencode($mode_filtre) ?>" target="_blank" class="btn btn-primary" style="box-shadow: 0 4px 14px rgba(79, 70, 229, 0.25);">
                <span>🖨️</span> Imprimer Bilan A4
            </a>
            <?php if (is_supervisor()): ?>
                <a href="transfert_boss.php" class="btn" style="background:#d97706; color:#ffffff; font-weight:700; box-shadow: 0 4px 14px rgba(217, 119, 6, 0.3);">
                    <span>👑</span> Verser au Boss
                </a>
            <?php endif; ?>
            <a href="add_depense.php" class="btn btn-danger">
                <span>💸</span> + Dépense
            </a>
        </div>
    </div>

    <!-- ── Cartes de Synthèse Financière Détaillée (Distinction Espèces vs MoMo vs Boss) ── -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 14px; margin-bottom: 24px;">
        
        <!-- 1. ESPÈCES AU TIROIR (LE CHIFFRE CLÉ EN MAIN) -->
        <div class="metric-card" style="border-left: 4px solid #10b981; background: #ffffff;">
            <div class="metric-card-header">
                <span class="metric-label" style="color: #047857; font-weight:800;">💵 Espèces au Tiroir</span>
                <span class="badge" style="background:#ecfdf5; color:#047857; font-weight:800; font-size:10px;">TIROIR GUICHET</span>
            </div>
            <div class="metric-value" style="color: #065f46; font-size:24px; font-weight:800;">
                <?= format_prix($solde_especes_tiroir) ?>
            </div>
            <div class="metric-sub" style="font-size:11.5px; color:#475569; margin-top:4px;">
                Entrées Espèces : <strong>+<?= format_prix($total_entrees_especes) ?></strong><br>
                Dépenses Espèces : <strong>-<?= format_prix($total_sorties_especes) ?></strong>
                <?php if ($total_verse_boss > 0): ?>
                    <br>Versé au Patron : <strong style="color:#d97706;">-<?= format_prix($total_verse_boss) ?></strong>
                <?php endif; ?>
            </div>
        </div>

        <!-- 2. MOBILE MONEY (MTN & ORANGE) -->
        <div class="metric-card" style="border-left: 4px solid #f59e0b; background: #ffffff;">
            <div class="metric-card-header">
                <span class="metric-label" style="color: #b45309; font-weight:800;">📱 Mobile Money</span>
                <span class="badge" style="background:#fffbeb; color:#b45309; font-weight:800; font-size:10px;">MTN / ORANGE</span>
            </div>
            <div class="metric-value" style="color: #92400e; font-size:24px; font-weight:800;">
                <?= format_prix($solde_momo_net) ?>
            </div>
            <div class="metric-sub" style="font-size:11.5px; color:#475569; margin-top:4px;">
                Reçu sur tél. : <strong>+<?= format_prix($total_entrees_momo) ?></strong><br>
                Dépensé via MoMo : <strong>-<?= format_prix($total_sorties_momo) ?></strong><br>
                <span style="font-style:italic; font-size:10.5px; color:#64748b;">(Non présent dans le tiroir physique)</span>
            </div>
        </div>

        <!-- 3. VERSEMENTS REMIS AU BOSS -->
        <div class="metric-card" style="border-left: 4px solid #8b5cf6; background: #ffffff;">
            <div class="metric-card-header">
                <span class="metric-label" style="color: #6d28d9; font-weight:800;">👑 Versé au Patron</span>
                <span class="badge" style="background:#f5f3ff; color:#6d28d9; font-weight:800; font-size:10px;">COFFRE BOSS</span>
            </div>
            <div class="metric-value" style="color: #5b21b6; font-size:24px; font-weight:800;">
                <?= format_prix($total_verse_boss) ?>
            </div>
            <div class="metric-sub" style="font-size:11.5px; color:#475569; margin-top:4px;">
                Remis en main propre au Boss<br>
                Déduit du tiroir des réceptionnistes
            </div>
        </div>

        <!-- 4. TOTAL GÉNÉRAL NET DU JOUR -->
        <div class="metric-card" style="border-left: 4px solid #3b82f6; background: #ffffff;">
            <div class="metric-card-header">
                <span class="metric-label" style="color: #1d4ed8; font-weight:800;">⚖️ Chiffre Net Total</span>
                <span class="badge" style="background:#eff6ff; color:#1d4ed8; font-weight:800; font-size:10px;">TOUS MODES</span>
            </div>
            <div class="metric-value" style="color: #1e3a8a; font-size:24px; font-weight:800;">
                <?= format_prix($solde_global_net) ?>
            </div>
            <div class="metric-sub" style="font-size:11.5px; color:#475569; margin-top:4px;">
                Recettes : <strong>+<?= format_prix($total_recettes_global) ?></strong><br>
                Charges : <strong>-<?= format_prix($total_depenses_global) ?></strong>
            </div>
        </div>

    </div>

    <!-- ── Barre de Filtres Avancés ── -->
    <div class="card" style="margin-bottom: 24px;">
        <div class="card-body" style="padding: 18px 24px;">
            <form method="GET" action="journal.php" style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-end;">
                
                <div style="min-width: 150px;">
                    <label class="form-label" style="font-size: 11.5px; margin-bottom: 4px; font-weight:700;">Période :</label>
                    <select name="periode" class="form-select" onchange="toggleCustomDates(this.value)">
                        <option value="aujourdhui" <?= $filtre_periode === 'aujourdhui' ? 'selected' : '' ?>>Aujourd'hui</option>
                        <option value="hier" <?= $filtre_periode === 'hier' ? 'selected' : '' ?>>Hier</option>
                        <option value="semaine" <?= $filtre_periode === 'semaine' ? 'selected' : '' ?>>Cette semaine</option>
                        <option value="mois" <?= $filtre_periode === 'mois' ? 'selected' : '' ?>>Ce mois</option>
                        <option value="personnalisee" <?= $filtre_periode === 'personnalisee' ? 'selected' : '' ?>>Plage personnalisée...</option>
                    </select>
                </div>

                <div id="customDates" style="display: <?= $filtre_periode === 'personnalisee' ? 'flex' : 'none' ?>; gap: 10px;">
                    <div>
                        <label class="form-label" style="font-size: 11.5px; margin-bottom: 4px; font-weight:700;">Du :</label>
                        <input type="date" name="date_debut" value="<?= $date_debut ?>" class="form-input">
                    </div>
                    <div>
                        <label class="form-label" style="font-size: 11.5px; margin-bottom: 4px; font-weight:700;">Au :</label>
                        <input type="date" name="date_fin" value="<?= $date_fin ?>" class="form-input">
                    </div>
                </div>

                <div style="min-width: 170px;">
                    <label class="form-label" style="font-size: 11.5px; margin-bottom: 4px; font-weight:700;">Employé / Caissière :</label>
                    <select name="id_user" class="form-select">
                        <option value="0">-- Tous les employés --</option>
                        <?php foreach ($employes as $emp): ?>
                            <option value="<?= $emp['id'] ?>" <?= $id_user == $emp['id'] ? 'selected' : '' ?>>
                                👤 <?= h($emp['nom'] . ' ' . $emp['prenom']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="min-width: 140px;">
                    <label class="form-label" style="font-size: 11.5px; margin-bottom: 4px; font-weight:700;">Mode Règlement :</label>
                    <select name="mode_paiement" class="form-select">
                        <option value="tous" <?= $mode_filtre === 'tous' ? 'selected' : '' ?>>Tous les modes</option>
                        <option value="especes" <?= $mode_filtre === 'especes' ? 'selected' : '' ?>>💵 Espèces seules</option>
                        <option value="mobile" <?= $mode_filtre === 'mobile' ? 'selected' : '' ?>>📱 Mobile Money seul</option>
                        <option value="carte" <?= $mode_filtre === 'carte' ? 'selected' : '' ?>>💳 Carte Bancaire</option>
                    </select>
                </div>

                <div style="min-width: 140px;">
                    <label class="form-label" style="font-size: 11.5px; margin-bottom: 4px; font-weight:700;">Type de Flux :</label>
                    <select name="type_flux" class="form-select">
                        <option value="tous" <?= $type_flux === 'tous' ? 'selected' : '' ?>>Tous les flux</option>
                        <option value="entrees" <?= $type_flux === 'entrees' ? 'selected' : '' ?>>Entrées (+) seules</option>
                        <option value="sorties" <?= $type_flux === 'sorties' ? 'selected' : '' ?>>Dépenses (-) seules</option>
                        <option value="versements_boss" <?= $type_flux === 'versements_boss' ? 'selected' : '' ?>>👑 Versements Boss</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary" style="height: 42px; font-weight:700;">
                    🔍 Filtrer
                </button>
                <a href="journal.php" class="btn btn-outline" style="height: 42px;">Réinitialiser</a>
            </form>
        </div>
    </div>

    <!-- ── Tableau Détaillé du Journal ── -->
    <div class="card">
        <div class="table-wrapper">
            <table class="table">
                <thead>
                    <tr>
                        <th style="width: 14%;">Date & Heure</th>
                        <th style="width: 11%;">Catégorie</th>
                        <th>Motif / Détail du flux</th>
                        <th style="width: 16%;">Opérateur</th>
                        <th style="width: 12%;">Règlement</th>
                        <th style="width: 14%; text-align: right;">Montant</th>
                        <th style="width: 9%; text-align: center;">Reçu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($mouvements)): ?>
                        <tr>
                            <td colspan="7" style="padding: 40px 20px; text-align: center; color: var(--text-light); font-style: italic;">
                                Aucune opération enregistrée pour les critères sélectionnés.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($mouvements as $m): 
                            $is_entree = ($m['type_mouvement'] === 'entree');
                            $is_vers_boss = (($m['categorie'] ?? '') === 'versement_patron');
                            $recu_url = '';
                            if ($is_entree && !empty($m['id_facture'])) {
                                $recu_url = BASE_URL . '/modules/facturation/print_ticket.php?id=' . $m['id_facture'];
                            } elseif (!empty($m['id_sortie_caisse'])) {
                                $recu_url = BASE_URL . '/modules/comptabilite/print_depense.php?id=' . $m['id_sortie_caisse'];
                            }
                        ?>
                            <tr>
                                <td style="color: var(--text-secondary); font-weight: 500;">
                                    <?= date('d/m/Y H:i', strtotime($m['date_heure'])) ?>
                                </td>
                                <td>
                                    <?php if ($is_entree): ?>
                                        <span class="badge badge-libre">🟢 ENTRÉE</span>
                                    <?php elseif ($is_vers_boss): ?>
                                        <span class="badge" style="background:#fef3c7; color:#b45309; border:1px solid #fde68a; font-weight:800;">👑 VERS. BOSS</span>
                                    <?php else: ?>
                                        <span class="badge badge-occupee">🔴 SORTIE</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong style="color: var(--text-primary); font-size:13.5px;"><?= h($m['libelle']) ?></strong>
                                    <?php if (!empty($m['reference_paiement'])): ?>
                                        <div style="font-size:11px; color:#64748b;">Réf: <?= h($m['reference_paiement']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span style="display:inline-flex; align-items:center; gap:6px; font-weight:600; color:#334155;">
                                        👤 <?= h(($m['user_prenom'] ?? '') . ' ' . ($m['user_nom'] ?? '')) ?: 'Système' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php 
                                    $pm = strtolower($m['mode_paiement'] ?? 'especes');
                                    if ($pm === 'especes'): ?>
                                        <span class="badge" style="background:#ecfdf5; color:#047857; font-weight:700;">💵 Espèces</span>
                                    <?php elseif ($pm === 'mobile'): ?>
                                        <span class="badge" style="background:#fffbeb; color:#b45309; font-weight:700;">📱 Mobile</span>
                                    <?php elseif ($pm === 'carte'): ?>
                                        <span class="badge" style="background:#eff6ff; color:#1d4ed8; font-weight:700;">💳 Carte</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:#f1f5f9; color:#475569; font-weight:700;"><?= ucfirst(h($pm)) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: right; font-weight: 800; font-size: 15px; color: <?= $is_entree ? '#059669' : ($is_vers_boss ? '#b45309' : '#e11d48') ?>;">
                                    <?= $is_entree ? '+' : '-' ?> <?= format_prix($m['montant']) ?>
                                </td>
                                <td style="text-align: center;">
                                    <?php if ($recu_url): ?>
                                        <a href="<?= $recu_url ?>" target="_blank" class="btn btn-sm btn-outline" style="padding: 4px 8px;" title="Imprimer le reçu">
                                            🖨️
                                        </a>
                                    <?php else: ?>
                                        <span style="color:#94a3b8;">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr style="background: #f8fafc; font-weight: 800; font-size: 14.5px; border-top: 2px solid var(--border-light);">
                        <td colspan="5" style="padding: 16px; text-align: right; color:#047857;">
                            💵 SOLDE ESPÈCES RÉEL AU TIROIR :
                        </td>
                        <td style="padding: 16px; text-align: right; color: #065f46; font-size: 18px;">
                            <?= format_prix($solde_especes_tiroir) ?>
                        </td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

</div>

<script>
function toggleCustomDates(val) {
    document.getElementById('customDates').style.display = (val === 'personnalisee') ? 'flex' : 'none';
}
</script>

<?php require_once '../../includes/footer.php'; ?>
