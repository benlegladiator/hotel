<?php
require_once '../../config/app.php';
require_once '../../config/db.php';
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';

require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id_res    = (int)($_POST['id_reservation'] ?? 0);
    $id_client = (int)($_POST['id_client']      ?? 0);

    if ($id_res && $id_client) {
        // Récupère réservation + prix nuit
        $stmt = $pdo->prepare(
            "SELECT r.id_chambre, r.type_reservation, r.date_arrivee, r.date_depart,
                    t.prix_nuit
             FROM reservations r
             LEFT JOIN chambres ch ON ch.id = r.id_chambre
             LEFT JOIN types_chambres t ON t.id = ch.id_type_chambre
             WHERE r.id = ?"
        );
        $stmt->execute([$id_res]);
        $res = $stmt->fetch();

        if ($res) {
            // Calcul montant séjour
            $nuits         = nb_nuits($res['date_arrivee'], $res['date_depart']);
            $prix_nuit     = (float)($res['prix_nuit'] ?? 0);
            $mont_sejour   = $nuits * $prix_nuit;

            // Montant services (commandes liées)
            $stmt_s = $pdo->prepare(
                "SELECT COALESCE(SUM(l.sous_total),0)
                 FROM commande_lignes l
                 JOIN commandes c ON c.id = l.id_commande
                 WHERE c.id_reservation = ?"
            );
            $stmt_s->execute([$id_res]);
            $mont_services = (float)$stmt_s->fetchColumn();

            $mont_total  = $mont_sejour + $mont_services;
            $mont_final  = $mont_total;

            // Vérifie si une facture existe déjà pour cette réservation
            $stmt_fac_exist = $pdo->prepare("SELECT id FROM factures WHERE id_reservation = ? ORDER BY id DESC LIMIT 1");
            $stmt_fac_exist->execute([$id_res]);
            $id_facture = (int)$stmt_fac_exist->fetchColumn();

            $mode_paiement = in_array($_POST['mode_paiement'] ?? '', ['especes', 'mobile', 'carte', 'autre']) ? $_POST['mode_paiement'] : 'especes';

            if ($id_facture > 0) {
                // Mise à jour de la facture existante (règlement complet lors du départ)
                $pdo->prepare("
                    UPDATE factures 
                    SET montant_sejour = ?, montant_services = ?, montant_total = ?, montant_final = ?, statut_paiement = 'payee', mode_paiement = IF(mode_paiement IS NULL OR mode_paiement = '', ?, mode_paiement)
                    WHERE id = ?
                ")->execute([$mont_sejour, $mont_services, $mont_total, $mont_final, $mode_paiement, $id_facture]);
            } else {
                // Créer la facture si elle n'existait pas encore
                $pdo->prepare("
                    INSERT INTO factures
                    (id_client, id_reservation, date_emission, montant_sejour, montant_services, montant_total, montant_final, statut_paiement, mode_paiement, id_receptionniste)
                    VALUES (?, ?, CURDATE(), ?, ?, ?, ?, 'payee', ?, ?)
                ")->execute([$id_client, $id_res, $mont_sejour, $mont_services, $mont_total, $mont_final, $mode_paiement, $_SESSION['user_id']]);
                $id_facture = (int)$pdo->lastInsertId();
            }

            // Enregistrer le flux de caisse réellement encaissé lors du départ
            $stmt_dp = $pdo->prepare("SELECT COALESCE(SUM(montant), 0) FROM mouvements_caisse WHERE id_reservation = ? AND type_mouvement = 'entree'");
            $stmt_dp->execute([$id_res]);
            $deja_encaisse = (float)$stmt_dp->fetchColumn();
            $reliquat_depart = max(0, $mont_final - $deja_encaisse);

            if ($reliquat_depart > 0) {
                $stmt_cl = $pdo->prepare("SELECT nom, prenom FROM clients WHERE id = ?");
                $stmt_cl->execute([$id_client]);
                $cl_info = $stmt_cl->fetch();
                $cl_nom = $cl_info ? " - {$cl_info['nom']} {$cl_info['prenom']}" : "";

                $stmt_mouv = $pdo->prepare("
                    INSERT INTO mouvements_caisse (type_mouvement, categorie, id_facture, id_reservation, libelle, montant, mode_paiement, date_mouvement, id_utilisateur, created_at)
                    VALUES ('entree', 'sejour', ?, ?, ?, ?, ?, CURDATE(), ?, NOW())
                ");
                $stmt_mouv->execute([
                    $id_facture, 
                    $id_res, 
                    "Règlement Clôture Départ$cl_nom", 
                    $reliquat_depart, 
                    $mode_paiement, 
                    $_SESSION['user_id']
                ]);
            }

            // Réservation → terminée + enregistrement de l'heure exacte de sortie
            $heure_sortie_str = date('d/m/Y à H:i');
            $pdo->prepare("UPDATE reservations SET statut='terminee', remarques = TRIM(CONCAT(COALESCE(remarques, ''), ' [Sortie le ', ?, ']')) WHERE id=?")
                ->execute([$heure_sortie_str, $id_res]);

            // Historique d'occupation → heure de sortie réelle
            try {
                $pdo->prepare("UPDATE historique_occupation SET date_depart_reelle = NOW(), statut_sejour = 'terminee' WHERE id_reservation = ? AND statut_sejour = 'en_cours'")
                    ->execute([$id_res]);
            } catch (Throwable $ignored) {}

            // Chambre → statut nettoyage + création tâche de ménage
            if ($res['type_reservation'] === 'chambre' && $res['id_chambre']) {
                $pdo->prepare("UPDATE chambres SET statut='nettoyage' WHERE id=?")->execute([$res['id_chambre']]);
                $pdo->prepare("
                    INSERT INTO taches_menage (id_chambre, type_tache, date_prevue, statut, notes) 
                    VALUES (?, 'sortie', CURDATE(), 'assignee', ?)
                ")->execute([$res['id_chambre'], "Sortie manuelle enregistrée le $heure_sortie_str"]);
            }

            set_flash('success', "🚪 Départ validé à " . date('H:i') . " ! La chambre est libérée et passée automatiquement en « À nettoyer ».");
            redirect(BASE_URL . '/modules/checkin_checkout/checkout.php');
        }
    }
}

redirect(BASE_URL . '/modules/checkin_checkout/checkout.php', 'error', 'Données invalides.');
