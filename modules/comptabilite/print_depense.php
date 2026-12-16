<?php
require_once '../../config/app.php';
require_once '../../config/db.php';
require_once '../../includes/functions.php';
require_once '../../includes/auth.php';

require_login();

$id  = post_int('id', $_GET['id'] ?? 0);
$ids_param = trim($_GET['ids'] ?? '');
$ids = [];
if ($ids_param !== '') {
    $ids = array_values(array_filter(array_map('intval', explode(',', $ids_param)), fn($v) => $v > 0));
}
if (empty($ids) && $id > 0) {
    $ids = [$id];
}
if (empty($ids)) redirect('index.php');

$placeholders = implode(',', array_fill(0, count($ids), '?'));
$stmt = $pdo->prepare("SELECT s.*, u.identifiant as agent_name, u.prenom as agent_prenom, u.nom as agent_nom 
                       FROM sorties_caisse s 
                       JOIN utilisateurs u ON s.id_utilisateur = u.id 
                       WHERE s.id IN ($placeholders)
                       ORDER BY s.id ASC");
$stmt->execute($ids);
$depenses_list = $stmt->fetchAll();

if (empty($depenses_list)) redirect('index.php', 'danger', 'Sortie introuvable.');

$depense = $depenses_list[0];
$is_combine_receipt = (count($depenses_list) > 1);
$montant_total_recu = array_sum(array_column($depenses_list, 'montant'));

$is_versement_patron = ($depense['categorie'] === 'versement_patron');
$ref_code = $is_combine_receipt
    ? '#VER-COMB-' . str_pad($depense['id'], 4, '0', STR_PAD_LEFT)
    : ($is_versement_patron ? '#VER-' : '#DEP-') . str_pad($depense['id'], 4, '0', STR_PAD_LEFT);

$titre_doc = $is_versement_patron 
    ? "REÇU DE DÉCHARGE / VERSEMENT EN CAISSE DU BOSS N° " . $ref_code
    : "BON DE SORTIE DE CAISSE & DÉPENSE N° " . $ref_code;

$page_title = $is_versement_patron 
    ? "Reçu de Décharge Versement Boss " . $ref_code
    : "Bon de Sortie de Caisse " . $ref_code;

require_once '../../includes/header.php';
?>

<div class="print-header">
    <h1><?= h(get_system_setting('nom_hotel', 'Alma Hotel')) ?></h1>
    <p><?= h(get_system_setting('adresse_hotel', '')) ?> — Tél: <?= h(get_system_setting('telephone_hotel', '')) ?></p>
    <h2><?= $titre_doc ?></h2>
    <p>Édité le <?= date('d/m/Y à H:i') ?></p>
</div>

<div class="page-header no-print" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px; margin-bottom:20px;">
    <div>
        <h1 class="page-header-title"><?= $titre_doc ?></h1>
        <p class="text-secondary" style="margin-top:4px;">
            <?= $is_versement_patron ? 'Pièce justificative de remise de fonds en main propre à la Direction / Boss' : 'Pièce justificative d\'un décaissement de stock / charge' ?>
        </p>
    </div>
    <div style="display:flex; gap:10px; flex-wrap:wrap;">
        <?php
            $from = $_GET['from'] ?? '';
            if ($from === 'transfert_boss') {
                $back_url = BASE_URL . '/modules/comptabilite/transfert_boss.php';
                $back_lbl = '← Retour Versement Boss';
            } elseif ($from === 'add_depense') {
                $back_url = BASE_URL . '/modules/comptabilite/add_depense.php';
                $back_lbl = '← Nouvelle Dépense';
            } else {
                $back_url = BASE_URL . '/modules/comptabilite/journal.php';
                $back_lbl = '← Retour Journal';
            }
        ?>
        <a href="<?= $back_url ?>" class="btn btn-primary"><?= $back_lbl ?></a>
        <button class="btn-print" onclick="window.print()">🖨️ Imprimer Pièce Justificative (A4)</button>
        <?php if ($from !== ''): ?>
            <a href="<?= BASE_URL ?>/modules/comptabilite/journal.php" class="btn btn-secondary">📊 Journal</a>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><h3 class="card-title"><?= $is_versement_patron ? '👑 Détails du Versement au Patron' : 'Détails de la Dépense / Achat Stock' ?></h3></div>
    <div class="card-body p-0">
        <table class="table">
            <tr>
                <th style="width:30%;">N° Référence</th>
                <td><strong><?= $ref_code ?></strong></td>
            </tr>
            <tr>
                <th>Date de l'Opération</th>
                <td><strong><?= format_date($depense['date_sortie']) ?></strong> (<?= date('H:i', strtotime($depense['created_at'])) ?>)</td>
            </tr>
            <tr>
                <th>Motif / Objet</th>
                <td><strong><?= h($depense['libelle']) ?></strong></td>
            </tr>
            <tr>
                <th>Type d'Opération</th>
                <td>
                    <?php if ($is_versement_patron): ?>
                        <span class="badge" style="background:#fef3c7; color:#b45309; border:1px solid #fde68a; font-weight:800;">
                            👑 <?= $is_combine_receipt ? 'VERSEMENT COMBINÉ CAISSE BOSS' : 'VERSEMENT CAISSE BOSS' ?>
                        </span>
                    <?php else: ?>
                        <span class="badge badge-reservee" style="text-transform:uppercase;"><?= h($depense['categorie']) ?></span>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th>Montant Transféré / Décaissé</th>
                <td><strong style="color: <?= $is_versement_patron ? '#d97706' : '#e11d48' ?>; font-size:22px;"><?= format_money($montant_total_recu) ?></strong></td>
            </tr>
            <tr>
                <th>Mode de Règlement</th>
                <td><strong style="text-transform:uppercase;"><?= h($depense['mode_paiement']) ?></strong></td>
            </tr>
            <tr>
                <th><?= $is_combine_receipt ? 'Caisses Déchargées' : 'Caissière / Agent Remettant' ?></th>
                <td>
                    <?php if ($is_combine_receipt): ?>
                        <div style="display:flex; flex-direction:column; gap:4px;">
                            <?php foreach ($depenses_list as $dl): ?>
                                <div>👤 <strong><?= h(trim($dl['agent_prenom'] . ' ' . $dl['agent_nom']) ?: $dl['agent_name']) ?></strong> : <strong><?= format_money($dl['montant']) ?></strong></div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        👤 <strong><?= h(trim($depense['agent_prenom'] . ' ' . $depense['agent_nom']) ?: $depense['agent_name']) ?></strong>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th>Notes / Observations</th>
                <td><?= h($depense['notes'] ?? 'Aucun détail supplémentaire') ?></td>
            </tr>
        </table>
    </div>
</div>

<div class="print-footer" style="margin-top:60px; display:flex; justify-content:space-between; text-align:left;">
    <div>
        <p><strong><?= $is_versement_patron ? 'Signature Caissière (Remettant des fonds) :' : 'Bénéficiaire / Fournisseur :' ?></strong></p>
        <p style="font-size:12px; color:#64748b;"><?= h(trim($depense['agent_prenom'] . ' ' . $depense['agent_nom']) ?: $depense['agent_name']) ?></p>
        <br><br>
        <p>___________________________</p>
    </div>
    <div style="text-align:right;">
        <p><strong><?= $is_versement_patron ? 'Signature Direction / Boss (Réceptionnaire) :' : 'Visa de la Direction / Caisse :' ?></strong></p>
        <p style="font-size:12px; color:#64748b;">M. le Directeur / Administrateur</p>
        <br><br>
        <p>___________________________</p>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>
