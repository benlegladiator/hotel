<?php
// ============================================================
// modules/comptabilite/process_depense.php
// ============================================================

require_once '../../config/app.php';
require_once '../../config/db.php';
require_once '../../includes/functions.php';
require_once '../../includes/auth.php';

require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $libelle        = post('libelle');
    $categorie      = post('categorie', 'fourniture');
    $montant        = post_float('montant');
    $date_sortie    = post('date_sortie', date('Y-m-d'));
    $mode_paiement  = post('mode_paiement', 'especes');
    $reference_recu = post('reference_recu');
    $notes          = post('notes');
    $user_id        = (int)(current_user()['id'] ?? 1);
    $remettant_raw  = $_POST['id_utilisateur_remettant'] ?? '';
    $is_combine     = ($categorie === 'versement_patron' && is_supervisor() && $remettant_raw === 'combine');

    // Si la direction ou chef réception enregistre un versement remis par une réceptionniste spécifique
    if (is_supervisor() && !$is_combine && !empty($remettant_raw)) {
        $user_id = (int)$remettant_raw;
    }

    if ($categorie === 'versement_patron' && !is_supervisor()) {
        set_flash('error', "Seul le Chef de Réception ou la Direction peut enregistrer un versement au Boss.");
        redirect('/dashboard.php');
    }

    // ── CAS SPÉCIAL : VERSEMENT COMBINÉ AU BOSS (Caisse Globale Réceptionnistes + Chef) ──
    if ($is_combine) {
        if (!$libelle || $montant <= 0 || !$date_sortie) {
            set_flash('error', "Veuillez renseigner le motif et un montant valide.");
            redirect('transfert_boss.php?mode=combine');
        }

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

        $caisses_actives = [];
        $total_combine   = 0.0;
        while ($r = $stmt_reps->fetch()) {
            $s = max(0.0, (float)$r['solde_brute']);
            if ($s > 0) {
                $r['solde'] = $s;
                $caisses_actives[] = $r;
                $total_combine += $s;
            }
        }

        if ($montant > $total_combine + 0.01) {
            set_flash('error', "Opération refusée : Vous tentez de verser " . format_prix($montant) . ", mais la somme totale de la caisse globale combinée n'est que de " . format_prix($total_combine) . ". Impossible de verser plus que la caisse globale !");
            redirect('transfert_boss.php?mode=combine');
        }

        try {
            $pdo->beginTransaction();
            $reste = $montant;
            $created_ids = [];
            $chef_nom = trim((current_user()['prenom'] ?? '') . ' ' . (current_user()['nom'] ?? ''));
            $note_combine = trim(($notes ? $notes . ' | ' : '') . "Décharge combinée validée par $chef_nom");

            $stmt_s = $pdo->prepare("
                INSERT INTO sorties_caisse (libelle, categorie, montant, date_sortie, mode_paiement, reference_recu, notes, id_utilisateur, created_at) 
                VALUES (?, 'versement_patron', ?, ?, 'especes', ?, ?, ?, NOW())
            ");
            $stmt_m = $pdo->prepare("
                INSERT INTO mouvements_caisse (type_mouvement, categorie, id_sortie_caisse, libelle, montant, mode_paiement, reference_paiement, date_mouvement, id_utilisateur, created_at)
                VALUES ('sortie', 'versement_patron', ?, ?, ?, 'especes', ?, ?, ?, NOW())
            ");

            foreach ($caisses_actives as $c) {
                if ($reste <= 0.001) break;
                $deduction = min($reste, $c['solde']);
                $lib_item  = $libelle . " — " . trim($c['prenom'] . ' ' . $c['nom']);

                $stmt_s->execute([$lib_item, $deduction, $date_sortie, $reference_recu, $note_combine, $c['id']]);
                $dep_id = (int)$pdo->lastInsertId();
                $created_ids[] = $dep_id;

                $stmt_m->execute([$dep_id, $lib_item, $deduction, $reference_recu, $date_sortie, $c['id']]);
                $reste -= $deduction;
            }

            $pdo->commit();
            set_flash('success', "👑 Versement combiné au Boss de " . format_prix($montant) . " enregistré ! Les caisses concernées ont été déchargées.");
            $qs = (count($created_ids) === 1) ? ('id=' . $created_ids[0]) : ('ids=' . implode(',', $created_ids));
            redirect("print_depense.php?$qs&from=transfert_boss");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            set_flash('error', "Erreur lors du versement combiné : " . $e->getMessage());
            redirect('transfert_boss.php?mode=combine');
        }
    }

    // ── VÉRIFICATION 1 : Le Boss ne peut pas retirer plus que ce qui est dans son coffre ──
    if ($categorie === 'prelevement_patron' || (is_admin() && (stripos($libelle, 'prélèvement') !== false || stripos($libelle, 'retrait patron') !== false))) {
        $total_versements_boss = (float)$pdo->query("SELECT COALESCE(SUM(montant), 0) FROM mouvements_caisse WHERE categorie = 'versement_patron'")->fetchColumn();
        $total_retraits_boss = (float)$pdo->query("
            SELECT COALESCE(SUM(montant), 0) FROM mouvements_caisse 
            WHERE categorie = 'prelevement_patron' 
               OR (id_utilisateur = 1 AND (categorie = 'depense' OR categorie = 'autre') AND (libelle LIKE '%prélèvement%' OR libelle LIKE '%retrait patron%'))
        ")->fetchColumn();
        $solde_boss_dispo = max(0, $total_versements_boss - $total_retraits_boss);

        if ($montant > $solde_boss_dispo) {
            set_flash('error', "Opération refusée : Vous tentez de retirer " . format_prix($montant) . ", or le solde disponible dans votre coffre n'est que de " . format_prix($solde_boss_dispo) . ". Impossible de retirer plus que ce qui est dans votre tiroir/coffre !");
            redirect('add_depense.php');
        }
    }

    // ── VÉRIFICATION 2 : Versement au patron ne peut pas dépasser le tiroir de l'employée ──
    if ($categorie === 'versement_patron') {
        $stmt_tiroir_rep = $pdo->prepare("
            SELECT 
                COALESCE(SUM(CASE WHEN type_mouvement = 'entree' THEN montant ELSE -montant END), 0)
            FROM mouvements_caisse 
            WHERE id_utilisateur = ? AND mode_paiement = 'especes'
        ");
        $stmt_tiroir_rep->execute([$user_id]);
        $solde_rep = max(0, (float)$stmt_tiroir_rep->fetchColumn());

        if ($montant > $solde_rep) {
            set_flash('error', "Opération impossible : Le montant du versement (" . format_prix($montant) . ") est supérieur aux espèces disponibles dans le tiroir de l'employé(e) (" . format_prix($solde_rep) . ").");
            redirect(is_supervisor() ? 'transfert_boss.php?id_user=' . $user_id : 'add_depense.php');
        }
    }

    // ── VÉRIFICATION 3 : Une caissière ne peut pas faire de dépense dépassant son tiroir ──
    if ($mode_paiement === 'especes' && !is_admin() && $categorie !== 'versement_patron') {
        $stmt_tiroir = $pdo->prepare("
            SELECT 
                COALESCE(SUM(CASE WHEN type_mouvement = 'entree' THEN montant ELSE -montant END), 0)
            FROM mouvements_caisse 
            WHERE id_utilisateur = ? AND mode_paiement = 'especes'
        ");
        $stmt_tiroir->execute([$user_id]);
        $solde_tiroir_dispo = max(0, (float)$stmt_tiroir->fetchColumn());

        if ($montant > $solde_tiroir_dispo) {
            set_flash('error', "Opération refusée : Vous tentez de décaisser " . format_prix($montant) . ", mais votre tiroir-caisse ne contient que " . format_prix($solde_tiroir_dispo) . " d'espèces.");
            redirect('add_depense.php');
        }
    }

    if ($libelle && $montant > 0 && $date_sortie) {
        $stmt = $pdo->prepare("
            INSERT INTO sorties_caisse (libelle, categorie, montant, date_sortie, mode_paiement, reference_recu, notes, id_utilisateur, created_at) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$libelle, $categorie, $montant, $date_sortie, $mode_paiement, $reference_recu, $notes, $user_id]);
        $depense_id = (int)$pdo->lastInsertId();

        // Enregistrer le mouvement de caisse
        $stmt_m = $pdo->prepare("
            INSERT INTO mouvements_caisse (type_mouvement, categorie, id_sortie_caisse, libelle, montant, mode_paiement, reference_paiement, date_mouvement, id_utilisateur, created_at)
            VALUES ('sortie', ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt_m->execute([$categorie, $depense_id, $libelle, $montant, $mode_paiement, $reference_recu, $date_sortie, $user_id]);

        if ($categorie === 'versement_patron') {
            set_flash('success', "👑 Versement au Patron de " . format_prix($montant) . " enregistré avec succès. Le reçu de décharge est prêt.");
            redirect("print_depense.php?id=$depense_id&from=transfert_boss");
        } elseif ($categorie === 'prelevement_patron') {
            set_flash('success', "👑 Prélèvement Patron de " . format_prix($montant) . " enregistré. La somme a été retirée de la trésorerie active.");
            redirect("print_depense.php?id=$depense_id&from=add_depense");
        } else {
            set_flash('success', "💸 Sortie de caisse de " . format_prix($montant) . " pour « $libelle » enregistrée avec succès.");
            redirect("print_depense.php?id=$depense_id&from=add_depense");
        }
    } else {
        set_flash('error', "Veuillez renseigner le motif et un montant valide.");
        redirect('add_depense.php');
    }
}

redirect(BASE_URL . '/dashboard.php');
