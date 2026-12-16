<?php
// ============================================================
// modules/parametres/reset_data.php
// Réinitialisation des données de test (Mise en production)
// Conserve les comptes utilisateurs, chambres, tarifs et paramètres.
// ============================================================

require_once '../../config/app.php';
require_once '../../config/db.php';
require_once '../../includes/functions.php';
require_once '../../includes/auth.php';

require_login();
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . '/modules/parametres/index.php?tab=reset');
}

$confirmation = strtoupper(trim($_POST['confirm_text'] ?? ''));
if ($confirmation !== 'REINITIALISER') {
    set_flash('error', "Confirmation invalide. Veuillez taper exactement REINITIALISER pour lancer la remise à zéro.");
    redirect(BASE_URL . '/modules/parametres/index.php?tab=reset');
}

// Tables transactionnelles de test à vider (tout sauf utilisateurs, chambres, types_chambres, parametres_systeme, etc.)
$tables_to_clear = [
    'mouvements_caisse',
    'sorties_caisse',
    'factures',
    'commande_lignes',
    'commandes',
    'taches_menage',
    'historique_occupation',
    'reservations',
    'clients',
];

try {
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");

    foreach ($tables_to_clear as $table) {
        try {
            $pdo->exec("TRUNCATE TABLE `$table`");
        } catch (PDOException $e) {
            // Fallback si TRUNCATE refusé par contrainte / privilège
            try {
                $pdo->exec("DELETE FROM `$table`");
                $pdo->exec("ALTER TABLE `$table` AUTO_INCREMENT = 1");
            } catch (PDOException $e2) {
                // Ignorer si la table n'existe pas encore
            }
        }
    }

    // Remettre toutes les chambres à l'état 'libre'
    $pdo->exec("UPDATE `chambres` SET `statut` = 'libre'");

    // Remettre les salles à 'libre' si la colonne existe
    try {
        $pdo->exec("UPDATE `salles` SET `statut` = 'libre'");
    } catch (PDOException $e) {}

    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

    set_flash('success', "✅ Système réinitialisé pour la mise en production ! Toutes les caisses, factures, réservations, ménages et clients de test ont été remis à zéro. Vos comptes utilisateurs, chambres et tarifs ont été conservés.");
    redirect(BASE_URL . '/modules/parametres/index.php?tab=reset&reset_done=1');
} catch (Throwable $e) {
    try {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    } catch (Throwable $ignored) {}
    set_flash('error', "Erreur lors de la réinitialisation : " . $e->getMessage());
    redirect(BASE_URL . '/modules/parametres/index.php?tab=reset');
}
