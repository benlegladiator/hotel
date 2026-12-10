<?php
// ============================================================
// modules/comptabilite/transfert_boss.php — Versement au Patron (Caisse Boss)
// ============================================================

require_once '../../config/app.php';
require_once '../../config/db.php';
require_once '../../includes/functions.php';
require_once '../../includes/auth.php';

require_login();
if (!is_supervisor()) {
    set_flash('error', 'Seul le Chef de Réception ou la Direction peut enregistrer un versement au Boss.');
    redirect('/dashboard.php');
}
$current_u   = current_user();
$pre_user_id = (int)($_GET['id_user'] ?? 0);
$pre_mode    = $_GET['mode'] ?? ($pre_user_id > 0 ? 'individuel' : 'combine');

// Calculer en temps réel le tiroir espèces de chaque réceptionniste + Chef Réceptionniste
$stmt_reps = $pdo->query("
    SELECT 
        u.id, u.nom, u.prenom, u.role,
        COALESCE((SELECT SUM(montant) FROM mouvements_caisse WHERE id_utilisateur = u.id AND type_mouvement = 'entree' AND mode_paiement = 'especes'), 0)
        - COALESCE((SELECT SUM(montant) FROM mouvements_caisse WHERE id_utilisateur = u.id AND type_mouvement = 'sortie' AND mode_paiement = 'especes'), 0)
        as solde_brute
    FROM utilisateurs u
    WHERE u.actif = 1 AND u.role IN ('receptionniste', 'chef_receptionniste')
    ORDER BY FIELD(u.role, 'receptionniste', 'chef_receptionniste'), u.nom ASC
");

$liste_reps    = [];
$total_combine = 0.0;
$pre_montant   = 0.0;

while ($r = $stmt_reps->fetch()) {
    $solde = max(0.0, (float)$r['solde_brute']);
    $r['solde_en_main'] = $solde;
    $total_combine += $solde;
    $liste_reps[] = $r;
    if ($pre_user_id > 0 && (int)$r['id'] === $pre_user_id) {
        $pre_montant = $solde;
    }
}

if ($pre_mode === 'combine' || $pre_user_id === 0) {
    $pre_montant = $total_combine;
} elseif (isset($_GET['montant']) && (float)$_GET['montant'] > 0) {
    $pre_montant = min((float)$_GET['montant'], $pre_montant);
}

$page_title = "Versement au Patron (Caisse Boss)";
require_once '../../includes/header.php';
?>

<div style="max-width: 800px; margin: 0 auto;">
    
    <div style="margin-bottom: 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;">
        <div>
            <h1 style="font-size: 22px; font-weight: 800; color: #d97706; margin: 0; line-height: 1.25; word-break: break-word;">👑 Versement au Patron / Caisse du Boss</h1>
            <p style="color: var(--text-secondary); margin-top: 4px; font-size: 13.5px;">
                Transférez une somme d'espèces d'un tiroir-caisse vers le coffre/compte du Patron (clôture ou versement).
            </p>
        </div>
        <a href="<?= BASE_URL ?>/modules/comptabilite/journal.php" class="btn btn-outline">← Retour Journal</a>
    </div>

    <!-- ── Note explicative / Traçabilité ── -->
    <div class="card" style="margin-bottom: 20px; border-left: 4px solid #f59e0b; background: #fffbeb;">
        <div class="card-body" style="padding: 16px 20px;">
            <div style="font-weight: 700; color: #92400e; font-size: 13.5px; margin-bottom: 4px;">
                📌 Centralisation & Décharge des Caisses Réceptionnistes
            </div>
            <div style="font-size: 12.5px; color: #78350f; line-height: 1.45;">
                En choisissant <strong>« Caisse Globale Combinée »</strong>, la somme versée au Boss est déduite automatiquement de l'ensemble des caisses (celles des réceptionnistes sont remises à <strong>0 FCFA</strong> en priorité, puis celle du Chef Réceptionniste).
                Il est <strong>impossible de verser plus que le total disponible</strong> dans la caisse globale.
            </div>
        </div>
    </div>

    <!-- ── État en direct de la Caisse Globale Combinée ── -->
    <div style="background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 14px 18px; margin-bottom: 20px;">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 10px;">
            <div style="font-size: 12px; font-weight: 800; color: #475569; text-transform: uppercase;">
                💵 Caisse Globale Combinée Disponible
            </div>
            <div style="font-size: 20px; font-weight: 900; color: #059669;">
                <?= format_prix($total_combine) ?>
            </div>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <?php foreach ($liste_reps as $lr): ?>
                <span style="font-size: 11.5px; padding: 4px 10px; border-radius: 20px; background: <?= $lr['solde_en_main'] > 0 ? '#ecfdf5' : '#f1f5f9' ?>; color: <?= $lr['solde_en_main'] > 0 ? '#065f46' : '#64748b' ?>; border: 1px solid <?= $lr['solde_en_main'] > 0 ? '#a7f3d0' : '#cbd5e1' ?>; font-weight: 700;">
                    <?= h($lr['prenom'] . ' ' . $lr['nom']) ?> : <?= format_prix($lr['solde_en_main']) ?>
                </span>
            <?php endforeach; ?>
        </div>
    </div>

    <form action="process_depense.php" method="POST" id="formTransfertBoss" class="card" style="box-shadow: var(--shadow-md); border-top: 4px solid #f59e0b;">
        
        <!-- Champs masqués pour forcer la catégorie versement_patron -->
        <input type="hidden" name="categorie" value="versement_patron">
        <input type="hidden" name="mode_paiement" value="especes">

        <div class="card-body" style="padding: 30px;">

            <?php if (!empty($liste_reps)): ?>
                <div class="form-group" style="margin-bottom: 20px;">
                    <label class="form-label" for="id_utilisateur_remettant">Source du Versement (Caisse à décharger) <span style="color:#e11d48;">*</span></label>
                    <select name="id_utilisateur_remettant" id="id_utilisateur_remettant" class="form-select" style="height:48px; font-weight:700;" onchange="updateMaxVersement()">
                        <option value="combine" data-max="<?= (float)$total_combine ?>" <?= ($pre_user_id === 0) ? 'selected' : '' ?>>
                            👑 Caisse Globale Combinée (Toutes les caisses réunies — Dispo : <?= format_prix($total_combine) ?>)
                        </option>
                        <?php foreach ($liste_reps as $lr): ?>
                            <option value="<?= $lr['id'] ?>" data-max="<?= (float)$lr['solde_en_main'] ?>" <?= ((int)$lr['id'] === $pre_user_id) ? 'selected' : '' ?>>
                                👤 <?= h($lr['prenom'] . ' ' . $lr['nom']) ?> (<?= $lr['role'] === 'chef_receptionniste' ? 'Chef Réception' : 'Réceptionniste' ?>) — Dispo : <?= format_prix($lr['solde_en_main']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            
            <div class="form-group" style="margin-bottom: 20px;">
                <label class="form-label" for="libelle">Motif / Contexte du Versement <span style="color:#e11d48;">*</span></label>
                <input type="text" id="libelle" name="libelle" class="form-input" required 
                       value="Versement d'espèces au Boss / Direction" 
                       placeholder="Ex: Versement d'espèces sur ordre de M. le Directeur" 
                       style="font-size:15px; font-weight:600; height:48px;">
            </div>

            <div class="form-grid-2" style="grid-template-columns: 1.2fr 1fr; gap: 16px; margin-bottom: 20px;">
                <div class="form-group">
                    <label class="form-label" for="montant">Montant Versé au Patron (FCFA) <span style="color:#e11d48;">*</span></label>
                    <input type="number" id="montant" name="montant" class="form-input" min="1" step="any" 
                           value="<?= $pre_montant > 0 ? (int)$pre_montant : '' ?>"
                           placeholder="Ex: 50000" required autofocus style="font-size:22px; font-weight:800; color:#d97706; height:48px;">
                </div>

                <div class="form-group">
                    <label class="form-label" for="date_sortie">Date du Versement</label>
                    <input type="date" id="date_sortie" name="date_sortie" class="form-input" value="<?= date('Y-m-d') ?>" required style="height:48px;">
                </div>
            </div>

            <div class="form-group" style="margin-bottom: 32px;">
                <label class="form-label" for="notes">Référence / Note de décharge (Optionnel)</label>
                <textarea id="notes" name="notes" class="form-textarea" rows="2" placeholder="Ex: Remis en main propre à 14h30 sur demande téléphonique du Boss..."></textarea>
            </div>

            <div style="display: flex; gap: 16px; align-items: center;">
                <button type="submit" class="btn btn-lg" style="background:#d97706; color:#ffffff; flex: 1; font-weight: 800; box-shadow: 0 4px 14px rgba(217, 119, 6, 0.35);">
                    <span>👑</span> Valider le Versement au Boss & Générer Reçu
                </button>
                <a href="<?= BASE_URL ?>/modules/comptabilite/journal.php" class="btn btn-outline btn-lg">Annuler</a>
            </div>

        </div>

    </form>
</div>

<script>
function getSelectedMax() {
    const sel = document.getElementById('id_utilisateur_remettant');
    if (!sel) return <?= (float)$total_combine ?>;
    const opt = sel.options[sel.selectedIndex];
    return parseFloat(opt.getAttribute('data-max')) || 0;
}

function updateMaxVersement() {
    const maxVal = getSelectedMax();
    const input = document.getElementById('montant');
    if (input) {
        input.max = maxVal;
        input.value = maxVal > 0 ? Math.floor(maxVal) : '';
    }
}

document.getElementById('formTransfertBoss')?.addEventListener('submit', function(e) {
    const montant = parseFloat(document.getElementById('montant').value) || 0;
    const maxDispo = getSelectedMax();
    if (montant <= 0) {
        e.preventDefault();
        alert("⚠️ Veuillez saisir un montant supérieur à 0 FCFA.");
        return false;
    }
    if (montant > maxDispo) {
        e.preventDefault();
        alert("⚠️ Opération impossible : Vous tentez de verser " + montant.toLocaleString() + " FCFA, mais la somme disponible dans la caisse sélectionnée n'est que de " + maxDispo.toLocaleString() + " FCFA.\n\nVous ne pouvez pas verser plus que le total de la caisse globale !");
        return false;
    }
});
</script>

<?php require_once '../../includes/footer.php'; ?>
