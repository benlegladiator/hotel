<?php
// ============================================================
// modules/comptabilite/print_journal.php
// Impression A4 du Journal de Caisse & Traçabilité
// ============================================================

require_once '../../config/app.php';
require_once '../../config/db.php';
require_once '../../includes/functions.php';
require_once '../../includes/auth.php';

require_login();

$filtre_periode = $_GET['periode'] ?? 'aujourdhui';
$date_debut     = $_GET['date_debut'] ?? date('Y-m-d');
$date_fin       = $_GET['date_fin'] ?? date('Y-m-d');
$id_user        = (int)($_GET['id_user'] ?? 0);
$type_flux      = $_GET['type_flux'] ?? 'tous';

// Récupérer les mouvements depuis la table centrale mouvements_caisse
$sql = "
    SELECT 
        m.id,
        m.type_mouvement,
        m.categorie,
        m.libelle,
        m.montant,
        m.mode_paiement,
        m.reference_paiement,
        m.date_mouvement,
        m.created_at as date_heure,
        u.nom as user_nom,
        u.prenom as user_prenom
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
    $sql .= " AND m.type_mouvement = 'sortie'";
}

$sql .= " ORDER BY m.date_mouvement ASC, m.created_at ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$mouvements = $stmt->fetchAll();

$total_entrees         = 0;
$total_sorties         = 0;
$total_depenses_reelles = 0;
$total_especes_in      = 0;
$total_especes_out     = 0;
$total_momo_in         = 0;
$total_momo_out        = 0;
$total_versement_boss  = 0;

foreach ($mouvements as $m) {
    $mt = (float)$m['montant'];
    $mp = $m['mode_paiement'] ?? 'especes';

    if ($m['type_mouvement'] === 'entree') {
        $total_entrees += $mt;
        if ($mp === 'especes') $total_especes_in += $mt;
        elseif ($mp === 'mobile') $total_momo_in += $mt;
    } else {
        $total_sorties += $mt;
        if ($mp === 'especes') $total_especes_out += $mt;
        elseif ($mp === 'mobile') $total_momo_out += $mt;
        if (($m['categorie'] ?? '') === 'versement_patron') {
            $total_versement_boss += $mt;
        } else {
            $total_depenses_reelles += $mt;
        }
    }
}

$tiroir_especes = max(0, $total_especes_in - $total_especes_out);
$solde_momo     = $total_momo_in - $total_momo_out;
$solde_net      = $total_entrees - $total_depenses_reelles;

$hotel_name    = get_system_setting('nom_hotel', 'Alma Hotel');
$hotel_tel     = get_system_setting('telephone_hotel', '');
$hotel_addr    = get_system_setting('adresse_hotel', '');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Journal de Caisse — <?= h($hotel_name) ?></title>
    <style>
        @page { size: A4; margin: 15mm; }
        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; font-size: 13px; color: #111; line-height: 1.4; margin: 0; padding: 20px; }
        .header { border-bottom: 2px solid #333; padding-bottom: 12px; margin-bottom: 20px; display: flex; justify-content: space-between; }
        .hotel-title { font-size: 20px; font-weight: bold; text-transform: uppercase; }
        .doc-title { font-size: 16px; font-weight: bold; text-align: right; color: #1e3a8a; }
        .summary-box { display: flex; justify-content: space-between; background: #f8fafc; border: 1px solid #cbd5e1; padding: 12px; border-radius: 6px; margin-bottom: 20px; }
        .summary-item { text-align: center; }
        .summary-label { font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .summary-val { font-size: 16px; font-weight: bold; margin-top: 4px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 30px; }
        th { background: #f1f5f9; border: 1px solid #cbd5e1; padding: 8px 10px; font-size: 12px; text-align: left; }
        td { border: 1px solid #e2e8f0; padding: 8px 10px; font-size: 12px; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .tag-entree { color: #166534; font-weight: bold; }
        .tag-sortie { color: #991b1b; font-weight: bold; }
        .signatures { display: flex; justify-content: space-between; margin-top: 40px; page-break-inside: avoid; }
        .sign-box { width: 45%; border-top: 1px dashed #64748b; padding-top: 8px; text-align: center; font-size: 12px; }
        .no-print-bar { background: #1e293b; color: #fff; padding: 10px 20px; display: flex; justify-content: space-between; align-items: center; margin: -20px -20px 20px -20px; }
        @media print {
            .no-print-bar { display: none; }
            body { padding: 0; }
        }
    </style>
</head>
<body>

    <div class="no-print-bar">
        <span>📄 Aperçu Impression A4 — Journal de Caisse Officiel</span>
        <div>
            <button onclick="window.print()" style="background:#10b981; color:#fff; border:none; padding:8px 16px; border-radius:4px; font-weight:bold; cursor:pointer;">🖨️ Imprimer / Enregistrer en PDF</button>
            <button onclick="window.close()" style="background:#64748b; color:#fff; border:none; padding:8px 12px; border-radius:4px; cursor:pointer; margin-left:8px;">Fermer</button>
        </div>
    </div>

    <div class="header">
        <div>
            <div class="hotel-title"><?= h($hotel_name) ?></div>
            <div><?= h($hotel_addr) ?></div>
            <div>Tél : <?= h($hotel_tel) ?></div>
        </div>
        <div>
            <div class="doc-title">JOURNAL DE CAISSE & TRAÇABILITÉ</div>
            <div>Période : Du <strong><?= format_date($date_debut) ?></strong> au <strong><?= format_date($date_fin) ?></strong></div>
            <div>Édité le : <?= date('d/m/Y à H:i') ?> par <?= h(current_user()['prenom'] . ' ' . current_user()['nom']) ?></div>
        </div>
    </div>

    <div class="summary-box" style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px;">
        <div class="summary-item" style="border-right: 1px solid #cbd5e1;">
            <div class="summary-label">💵 Espèces au Tiroir</div>
            <div class="summary-val" style="color:#15803d;"><?= format_prix($tiroir_especes) ?></div>
            <div style="font-size: 10px; color: #64748b;">(Encaissé - Sorties - Remises)</div>
        </div>
        <div class="summary-item" style="border-right: 1px solid #cbd5e1;">
            <div class="summary-label">📱 Mobile Money (OM/MoMo)</div>
            <div class="summary-val" style="color:#4f46e5;"><?= format_prix($solde_momo) ?></div>
            <div style="font-size: 10px; color: #64748b;">(Non physique en tiroir)</div>
        </div>
        <div class="summary-item" style="border-right: 1px solid #cbd5e1;">
            <div class="summary-label">👑 Versé au Patron</div>
            <div class="summary-val" style="color:#d97706;"><?= format_prix($total_versement_boss) ?></div>
            <div style="font-size: 10px; color: #64748b;">(Remises déchargées)</div>
        </div>
        <div class="summary-item">
            <div class="summary-label">⚖️ Chiffre Net Total</div>
            <div class="summary-val" style="color:#0f172a; font-size:17px;"><?= format_prix($solde_net) ?></div>
            <div style="font-size: 10px; color: #64748b;"><?= count($mouvements) ?> mouvement(s)</div>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width: 15%;">Date & Heure</th>
                <th style="width: 12%;">Flux</th>
                <th>Motif / Détail de l'opération</th>
                <th style="width: 18%;">Responsable</th>
                <th style="width: 10%;">Mode</th>
                <th style="width: 15%;" class="text-right">Montant</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($mouvements)): ?>
                <tr>
                    <td colspan="6" class="text-center" style="padding: 20px; color: #64748b;">Aucun mouvement enregistré sur cette période.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($mouvements as $m): ?>
                    <tr>
                        <td><?= date('d/m/Y H:i', strtotime($m['date_heure'])) ?></td>
                        <td class="<?= $m['type_mouvement'] === 'entree' ? 'tag-entree' : 'tag-sortie' ?>">
                            <?= $m['type_mouvement'] === 'entree' ? '🟢 ENTRÉE' : '🔴 SORTIE' ?>
                        </td>
                        <td><?= h($m['libelle']) ?></td>
                        <td><?= h(($m['user_prenom'] ?? '') . ' ' . ($m['user_nom'] ?? '')) ?: 'N/A' ?></td>
                        <td style="text-transform: capitalize;"><?= h($m['mode_paiement'] ?? 'Espèces') ?></td>
                        <td class="text-right" style="font-weight: bold; color: <?= $m['type_mouvement'] === 'entree' ? '#15803d' : '#b91c1c' ?>;">
                            <?= $m['type_mouvement'] === 'entree' ? '+' : '-' ?> <?= format_prix($m['montant']) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
        <tfoot>
            <tr style="background:#f8fafc; font-weight:bold; font-size:13px;">
                <td colspan="5" class="text-right">SOLDE NET RESTANT EN CAISSE :</td>
                <td class="text-right" style="color: <?= $solde_net >= 0 ? '#15803d' : '#b91c1c' ?>; font-size:14px;"><?= format_prix($solde_net) ?></td>
            </tr>
        </tfoot>
    </table>

    <div class="signatures">
        <div class="sign-box">
            <strong>Signature de la Caissière / Responsable de quart</strong><br>
            <br><br><br>
            (Nom et prénom)
        </div>
        <div class="sign-box">
            <strong>Visa de la Direction / Contrôle Patron</strong><br>
            <br><br><br>
            (Date et signature)
        </div>
    </div>

</body>
</html>
