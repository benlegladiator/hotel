<?php
// ============================================================
// modules/checkin_checkout/sync_offline.php
// Synchronisation centralisée multi-opérations hors-ligne :
// Arrivées, Départs (Check-out), Dépenses, Ménages, Bascules Sieste ➔ Nuitée
// ============================================================

header('Content-Type: application/json; charset=utf-8');
require_once '../../config/app.php';
require_once '../../config/db.php';
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';

ini_set('display_errors', 0);
error_reporting(E_ALL);

$response = [
    'success' => false,
    'message' => '',
    'synced_checkins' => [],
    'synced_checkouts' => [],
    'synced_depenses' => [],
    'synced_cleanings' => [],
    'synced_bascules' => [],
    'details' => []
];

try {
    $raw_input = file_get_contents('php://input');
    if (empty($raw_input)) {
        throw new Exception("Aucune donnée reçue pour la synchronisation.");
    }

    $payload = json_decode($raw_input, true);
    if (!is_array($payload)) {
        throw new Exception("Format JSON invalide.");
    }

    // Normalisation du payload
    $checkins  = $payload['checkins']  ?? [];
    $checkouts = $payload['checkouts'] ?? [];
    $depenses  = $payload['depenses']  ?? [];
    $cleanings = $payload['cleanings'] ?? [];
    $bascules  = $payload['bascules']  ?? [];

    // Compatibilité ascendante avec ancien format (tableau direct de checkins)
    if (isset($payload[0]) && is_array($payload[0]) && empty($checkins)) {
        $checkins = $payload;
    }

    $total_items = count($checkins) + count($checkouts) + count($depenses) + count($cleanings) + count($bascules);
    if ($total_items === 0) {
        $response['success'] = true;
        $response['message'] = "Aucune opération en attente de synchronisation.";
        echo json_encode($response);
        exit;
    }

    $current_u = current_user();
    $default_user_id = (int)($current_u['id'] ?? 1);
    $user_name = trim(($current_u['prenom'] ?? '') . ' ' . ($current_u['nom'] ?? 'Caissière'));

    // ========================================================
    // 1. SYNCHRONISATION DES ARRIVÉES (CHECK-IN)
    // ========================================================
    $synced_checkins = [];
    $stmt_find_res_ref = $pdo->prepare("SELECT id FROM reservations WHERE remarques LIKE ? LIMIT 1");

    foreach ($checkins as $item) {
        $local_id = $item['id'] ?? null;
        $offline_ref = trim($item['reference'] ?? '');

        // Idempotence
        if (!empty($offline_ref)) {
            $stmt_find_res_ref->execute(['%[' . $offline_ref . ']%']);
            $existing_res_id = $stmt_find_res_ref->fetchColumn();
            if ($existing_res_id) {
                if ($local_id !== null) $synced_checkins[] = $local_id;
                continue;
            }
        }

        try {
            $pdo->beginTransaction();

            $user_id = (int)($item['user_id'] ?? $default_user_id);
            $nom = trim($item['nom'] ?? '');
            $prenom = trim($item['prenom'] ?? '');
            $date_naissance = !empty($item['date_naissance']) ? trim($item['date_naissance']) : null;
            $lieu_naissance = trim($item['lieu_naissance'] ?? '');
            $telephone = trim($item['telephone'] ?? '');
            $type_piece = trim($item['type_piece'] ?? 'CNI');
            $numero_piece = trim($item['numero_piece'] ?? '');
            $nationalite = trim($item['nationalite'] ?? 'Camerounaise');
            $profession = trim($item['profession'] ?? '');
            $adresse = trim($item['adresse'] ?? '');
            $email = trim($item['email'] ?? '');
            $type_sejour = in_array($item['type_sejour'] ?? '', ['nuitee', 'sieste']) ? $item['type_sejour'] : 'nuitee';
            $est_pour_tiers = !empty($item['est_pour_tiers']);
            $nom_occupant_reel = trim($item['nom_occupant_reel'] ?? '');
            $id_chambre = (int)($item['id_chambre'] ?? 0);
            $nb_nuits = max(1, (int)($item['nb_nuits'] ?? 1));
            $date_arrivee = !empty($item['date_arrivee']) ? $item['date_arrivee'] : date('Y-m-d');
            $montant_paye = (float)($item['montant_paye'] ?? 0);
            $mode_paiement = in_array($item['mode_paiement'] ?? '', ['especes', 'carte', 'mobile', 'autre']) ? $item['mode_paiement'] : 'especes';

            $piece_identite = $numero_piece;
            if ($numero_piece && $type_piece && stripos($numero_piece, $type_piece) === false) {
                $piece_identite = "$type_piece $numero_piece";
            }

            if (empty($nom) || empty($prenom) || $id_chambre <= 0) {
                throw new Exception("Nom, prénom et chambre obligatoires.");
            }

            // Gestion Client
            $id_client = (int)($item['id_client_existant'] ?? 0);
            if ($id_client <= 0) {
                $stmt_c = $pdo->prepare("SELECT id FROM clients WHERE nom = ? AND prenom = ? LIMIT 1");
                $stmt_c->execute([$nom, $prenom]);
                $c_found = $stmt_c->fetchColumn();
                if ($c_found) {
                    $id_client = (int)$c_found;
                    $pdo->prepare("
                        UPDATE clients 
                        SET telephone = IF(? != '', ?, telephone),
                            piece_identite = IF(? != '', ?, piece_identite),
                            profession = IF(? != '', ?, profession),
                            nb_sejours = nb_sejours + 1
                        WHERE id = ?
                    ")->execute([$telephone, $telephone, $piece_identite, $piece_identite, $profession, $profession, $id_client]);
                } else {
                    $stmt_ins = $pdo->prepare("
                        INSERT INTO clients (nom, prenom, date_naissance, lieu_naissance, profession, telephone, piece_identite, nationalite, adresse, email, nb_sejours)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                    ");
                    $stmt_ins->execute([$nom, $prenom, $date_naissance, $lieu_naissance ?: null, $profession ?: null, $telephone, $piece_identite, $nationalite, $adresse, $email]);
                    $id_client = (int)$pdo->lastInsertId();
                }
            }

            // Chambre & Tarifs
            $stmt_ch = $pdo->prepare("
                SELECT c.id, c.numero, tc.prix_nuit, tc.prix_sieste 
                FROM chambres c 
                JOIN types_chambres tc ON c.id_type_chambre = tc.id 
                WHERE c.id = ?
            ");
            $stmt_ch->execute([$id_chambre]);
            $chambre = $stmt_ch->fetch();
            if (!$chambre) throw new Exception("Chambre ID $id_chambre introuvable.");

            if ($type_sejour === 'sieste') {
                $montant_total = (float)($chambre['prix_sieste'] ?? 10000);
                $date_depart = $date_arrivee;
                $remarque_sejour = 'Sieste / Passage';
            } else {
                $montant_total = (float)$chambre['prix_nuit'] * $nb_nuits;
                $date_depart = date('Y-m-d', strtotime("$date_arrivee +$nb_nuits days"));
                $remarque_sejour = "Arrivée Walk-in ($nb_nuits nuit(s))";
            }

            if (!empty($offline_ref)) $remarque_sejour .= " [$offline_ref]";
            if ($est_pour_tiers && !empty($nom_occupant_reel)) $remarque_sejour .= " [Occupant : $nom_occupant_reel]";

            // Réservation
            $stmt_res = $pdo->prepare("
                INSERT INTO reservations (id_client, id_chambre, type_reservation, date_arrivee, date_depart, statut, nb_personnes, remarques, id_receptionniste)
                VALUES (?, ?, 'chambre', ?, ?, 'en_cours', 1, ?, ?)
            ");
            $stmt_res->execute([$id_client, $id_chambre, $date_arrivee, $date_depart, $remarque_sejour, $user_id]);
            $id_reservation = (int)$pdo->lastInsertId();

            // Chambre occupée
            $pdo->prepare("UPDATE chambres SET statut = 'occupee' WHERE id = ?")->execute([$id_chambre]);

            // Facture
            $statut_paiement = ($montant_paye >= $montant_total) ? 'payee' : ($montant_paye > 0 ? 'partielle' : 'impayee');
            $stmt_fac = $pdo->prepare("
                INSERT INTO factures (id_client, id_reservation, date_emission, montant_sejour, montant_services, montant_total, montant_final, statut_paiement, mode_paiement, reference_paiement, id_receptionniste)
                VALUES (?, ?, CURDATE(), ?, 0, ?, ?, ?, ?, ?, ?)
            ");
            $stmt_fac->execute([$id_client, $id_reservation, $montant_total, $montant_total, $montant_total, $statut_paiement, $mode_paiement, $offline_ref, $user_id]);
            $id_facture = (int)$pdo->lastInsertId();

            // Mouvement de caisse réel
            if ($montant_paye > 0) {
                $pdo->prepare("
                    INSERT INTO mouvements_caisse (type_mouvement, categorie, id_facture, id_reservation, libelle, montant, mode_paiement, reference_paiement, date_mouvement, id_utilisateur, created_at)
                    VALUES ('entree', ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, NOW())
                ")->execute([$type_sejour === 'sieste' ? 'sieste' : 'sejour', $id_facture, $id_reservation, "Encaissement Arrivée (Synchro) - $nom $prenom", $montant_paye, $mode_paiement, $offline_ref, $user_id]);
            }

            // Historique d'occupation
            $stmt_hist = $pdo->prepare("
                INSERT INTO historique_occupation (id_chambre, id_reservation, id_client, date_arrivee, date_depart_prevue, statut_sejour, id_receptionniste, remarques)
                VALUES (?, ?, ?, NOW(), ?, 'en_cours', ?, ?)
            ");
            $stmt_hist->execute([$id_chambre, $id_reservation, $id_client, $date_depart . ' 12:00:00', $user_id, $remarque_sejour]);

            $pdo->commit();
            if ($local_id !== null) $synced_checkins[] = $local_id;
        } catch (Exception $subEx) {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    // ========================================================
    // 2. SYNCHRONISATION DES DÉPARTS (CHECK-OUT)
    // ========================================================
    $synced_checkouts = [];
    foreach ($checkouts as $item) {
        $local_id = $item['id'] ?? null;
        $id_res = (int)($item['id_reservation'] ?? 0);
        $id_client = (int)($item['id_client'] ?? 0);

        if ($id_res <= 0) continue;

        try {
            $pdo->beginTransaction();

            $stmt_res = $pdo->prepare("SELECT id, id_chambre, statut FROM reservations WHERE id = ?");
            $stmt_res->execute([$id_res]);
            $res = $stmt_res->fetch();

            if ($res) {
                // Clôture réservation
                $pdo->prepare("UPDATE reservations SET statut = 'terminee' WHERE id = ?")->execute([$id_res]);

                // Mise à jour facture en payée
                $pdo->prepare("UPDATE factures SET statut_paiement = 'payee' WHERE id_reservation = ?")->execute([$id_res]);

                // Chambre en nettoyage
                if ($res['id_chambre']) {
                    $pdo->prepare("UPDATE chambres SET statut = 'nettoyage' WHERE id = ?")->execute([$res['id_chambre']]);
                    $pdo->prepare("
                        INSERT INTO taches_menage (id_chambre, type_tache, date_prevue, statut) 
                        VALUES (?, 'sortie', CURDATE(), 'assignee')
                    ")->execute([$res['id_chambre']]);
                }

                // Clôture historique occupation
                $pdo->prepare("
                    UPDATE historique_occupation 
                    SET statut_sejour = 'termine', date_depart_effective = NOW() 
                    WHERE id_reservation = ? AND statut_sejour = 'en_cours'
                ")->execute([$id_res]);
            }

            $pdo->commit();
            if ($local_id !== null) $synced_checkouts[] = $local_id;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    // ========================================================
    // 3. SYNCHRONISATION DES DÉPENSES / SORTIES DE CAISSE
    // ========================================================
    $synced_depenses = [];
    $stmt_find_dep = $pdo->prepare("SELECT id FROM sorties_caisse WHERE reference_recu = ? LIMIT 1");

    foreach ($depenses as $item) {
        $local_id = $item['id'] ?? null;
        $offline_ref = trim($item['reference'] ?? '');
        $libelle = trim($item['libelle'] ?? '');
        $montant = (float)($item['montant'] ?? 0);
        $categorie = trim($item['categorie'] ?? 'autre');
        $date_sortie = !empty($item['date_sortie']) ? $item['date_sortie'] : date('Y-m-d');
        $mode_paiement = trim($item['mode_paiement'] ?? 'especes');
        $notes = trim($item['notes'] ?? '');

        if (empty($libelle) || $montant <= 0) continue;

        // Idempotence
        if (!empty($offline_ref)) {
            $stmt_find_dep->execute([$offline_ref]);
            if ($stmt_find_dep->fetchColumn()) {
                if ($local_id !== null) $synced_depenses[] = $local_id;
                continue;
            }
        }

        try {
            $stmt_ins_dep = $pdo->prepare("
                INSERT INTO sorties_caisse (libelle, categorie, montant, date_sortie, mode_paiement, reference_recu, notes, id_utilisateur, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt_ins_dep->execute([$libelle, $categorie, $montant, $date_sortie, $mode_paiement, $offline_ref, $notes, $default_user_id]);
            $new_dep_id = (int)$pdo->lastInsertId();

            $pdo->prepare("
                INSERT INTO mouvements_caisse (type_mouvement, categorie, id_sortie_caisse, libelle, montant, mode_paiement, reference_paiement, date_mouvement, id_utilisateur, created_at)
                VALUES ('sortie', ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ")->execute([$categorie, $new_dep_id, $libelle, $montant, $mode_paiement, $offline_ref, $date_sortie, $default_user_id]);

            if ($local_id !== null) $synced_depenses[] = $local_id;
        } catch (Exception $e) {}
    }

    // ========================================================
    // 4. SYNCHRONISATION DES MÉNAGES (1-CLIC QUICK CLEAN)
    // ========================================================
    $synced_cleanings = [];
    foreach ($cleanings as $item) {
        $local_id = $item['id'] ?? null;
        $id_chambre = (int)($item['id_chambre'] ?? 0);

        if ($id_chambre <= 0) continue;

        try {
            $pdo->beginTransaction();

            // Mettre la chambre en statut libre
            $pdo->prepare("UPDATE chambres SET statut = 'libre' WHERE id = ?")->execute([$id_chambre]);

            // Clôturer la tâche de ménage
            $stmt_tk = $pdo->prepare("
                INSERT INTO taches_menage (id_chambre, id_utilisateur, type_tache, priorite, date_prevue, heure_fin, statut, notes)
                VALUES (?, ?, 'sortie', 'normale', CURDATE(), NOW(), 'terminee', ?)
            ");
            $stmt_tk->execute([$id_chambre, $default_user_id, "Nettoyée et prête (Validée par synchro hors-ligne)"]);

            $pdo->commit();
            if ($local_id !== null) $synced_cleanings[] = $local_id;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    // ========================================================
    // 5. SYNCHRONISATION DES BASCULES (SIESTE ➔ NUITÉE)
    // ========================================================
    $synced_bascules = [];
    foreach ($bascules as $item) {
        $local_id = $item['id'] ?? null;
        $id_res = (int)($item['id_reservation'] ?? 0);
        $montant_paye = (float)($item['montant_paye'] ?? 0);
        $mode_paiement = trim($item['mode_paiement'] ?? 'especes');

        if ($id_res <= 0) continue;

        try {
            $pdo->beginTransaction();

            $stmt_b = $pdo->prepare("
                SELECT r.*, tc.prix_nuit 
                FROM reservations r 
                JOIN chambres ch ON r.id_chambre = ch.id 
                JOIN types_chambres tc ON ch.id_type_chambre = tc.id 
                WHERE r.id = ?
            ");
            $stmt_b->execute([$id_res]);
            $res = $stmt_b->fetch();

            if ($res) {
                $nouvelle_date_depart = date('Y-m-d', strtotime($res['date_arrivee'] . ' +1 day'));
                if ($nouvelle_date_depart <= date('Y-m-d')) {
                    $nouvelle_date_depart = date('Y-m-d', strtotime('+1 day'));
                }

                $remarque = $res['remarques'] . ' [Prolongation Nuitée synchro hors-ligne]';

                $pdo->prepare("UPDATE reservations SET date_depart = ?, remarques = ? WHERE id = ?")
                    ->execute([$nouvelle_date_depart, $remarque, $id_res]);

                $prix_nuit = (float)$res['prix_nuit'];
                $pdo->prepare("
                    UPDATE factures 
                    SET montant_sejour = ?, montant_total = ?, montant_final = ?, statut_paiement = 'payee', mode_paiement = ? 
                    WHERE id_reservation = ?
                ")->execute([$prix_nuit, $prix_nuit, $prix_nuit, $mode_paiement, $id_res]);

                $pdo->prepare("
                    UPDATE historique_occupation 
                    SET date_depart_prevue = ? 
                    WHERE id_reservation = ? AND statut_sejour = 'en_cours'
                ")->execute([$nouvelle_date_depart . ' 12:00:00', $id_res]);

                if ($montant_paye > 0) {
                    $pdo->prepare("
                        INSERT INTO mouvements_caisse (type_mouvement, categorie, id_reservation, libelle, montant, mode_paiement, date_mouvement, id_utilisateur, created_at)
                        VALUES ('entree', 'reliquat_bascule', ?, ?, ?, ?, CURDATE(), ?, NOW())
                    ")->execute([$id_res, "Prolongation Sieste ➔ Nuitée (Synchro) - Ch. {$res['id_chambre']}", $montant_paye, $mode_paiement, $default_user_id]);
                }
            }

            $pdo->commit();
            if ($local_id !== null) $synced_bascules[] = $local_id;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    $total_synced = count($synced_checkins) + count($synced_checkouts) + count($synced_depenses) + count($synced_cleanings) + count($synced_bascules);

    $response['success'] = true;
    $response['synced_checkins'] = $synced_checkins;
    $response['synced_checkouts'] = $synced_checkouts;
    $response['synced_depenses'] = $synced_depenses;
    $response['synced_cleanings'] = $synced_cleanings;
    $response['synced_bascules'] = $synced_bascules;
    $response['message'] = "$total_synced opération(s) synchronisée(s) avec succès (Arrivées, Départs, Dépenses, Ménages, Bascules).";

} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $response['success'] = false;
    $response['message'] = $e->getMessage();
}

echo json_encode($response);
