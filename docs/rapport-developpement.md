# Podlab au cinéma : rapport de développement du site

**Projet :** billetterie et direct en ligne de « Edgar-Yves : Moi, à quatre pattes ?! » (Podlab × Bénin Bouge)
**Site :** podlab.beninbouge.com
**Date du rapport :** 30 novembre 2026, après la série de séances des 22 et 29 novembre

> **Sources et limites.** Ce rapport s'appuie sur le code, l'historique Git (33 commits) et une exécution des tests en local. Le site en production, Tick Africa, Google Analytics et Meta n'ont pas été consultés. Il ne contient donc aucun chiffre de vente ni d'audience : un tableau à compléter figure en section 7.

---

## 1. Synthèse

En douze jours (du 18 au 29 novembre), le site est passé d'une page d'annonce à une plateforme événementielle complète :

- une **billetterie intégrée** (places en salle et accès au direct) reliée à l'API Tick Africa ;
- un **direct payant protégé** par code de billet ;
- un **back-office** pour gérer les événements, les salles, les directs, l'affiche et les réglages ;
- un **suivi des ventes** et un **rapport détaillé** par événement ;
- une **mesure d'audience et publicitaire** soumise à l'accord du visiteur.

**À traiter en priorité :** une clé Tick Africa **de production** est enregistrée dans un fichier versionné et envoyée sur GitHub. Elle doit être révoquée et remplacée (voir section 9).

**Orientation proposée :** passer tout de suite le site en mode « après-événement », puis en faire un outil réutilisable pour les prochaines éditions, si une suite est envisagée.

---

## 2. Chronologie

| Date (nov.) | Étape | Principaux apports |
|---|---|---|
| 18 | Lancement | Socle Symfony, page d'accueil, barre de réservation fixe sur mobile |
| 19 | Contenu et direct | Contact, affiche, bande-annonce avec mini-lecteur, première version de `/live` et de l'administration |
| 20 | Parcours et billets | Fenêtres d'achat par étapes ; validation des billets du direct par l'API Tick Africa |
| 22 | Billetterie intégrée | Commande sur le site, page de retour, premiers tests, secondes séances déplacées du 28 au 29, diagnostic des erreurs de commande |
| 23 | Ventes | Affichage des places restantes, page `/ventes` et sa version mobile |
| 24 | Mesure et administration | Google Analytics avec bandeau cookies, simplification de `/ventes`, **refonte** : programme géré depuis l'administration |
| 25 | Publicité | Pixel Meta et suivi des achats pour l'achat média |
| 26 | Régie du direct | Habillage publicitaire en L, diffusion d'une vidéo enregistrée comme un direct |
| 29 | Jour de séance | Codes promo, vente des accès au direct par l'API, correctif, rapport complet |

---

## 3. Fonctionnalités

### 3.1 Site public (`/`)

- Affiche et billetterie réunies sur le premier écran, avec ajustement automatique de l'affiche à la hauteur du formulaire.
- Sections : le spectacle, le concept, l'invité, le public visé, le programme, les salles, les partenaires.
- Bande-annonce lancée au clic, qui passe en miniature quand on fait défiler la page.
- Compte à rebours vers la prochaine séance.
- Statuts de séance : en vente, sold out, terminée, bientôt.
- Bandeau « direct en cours » menant à `/live`.
- Barre de réservation fixe sur mobile.
- Aperçu enrichi lors du partage du lien (WhatsApp, Facebook, LinkedIn, X).

### 3.2 Billetterie (`/billetterie`)

- Choix du billet, quantité (10 au maximum par commande), coordonnées et code promo facultatif.
- Prix et places restantes lus chez Tick Africa.
- Paiement par Mobile Money ou carte sur Tick Africa, puis retour sur `/billetterie/merci` avec l'état du paiement.
- Vente des accès au direct par le même formulaire, avec acceptation obligatoire des règles, vérifiée aussi par le serveur.
- Présélection d'une séance par lien direct (`/?seance=...`), utile pour les campagnes.
- Numéros béninois convertis au format international, y compris l'ancien format à 8 chiffres.
- Messages d'erreur compréhensibles pour l'acheteur, et explication détaillée côté administration.

### 3.3 Direct en ligne (`/live`)

**Accès**
- Code de billet Tick Africa, validé à la première saisie.
- Un seul appareil à la fois : le dernier connecté prend la main.
- Un code n'ouvre que le direct pour lequel il a été validé.
- Blocage temporaire après 8 essais en échec (fenêtre de 10 minutes, par adresse IP).

**Lecteur**
- Lecteur YouTube verrouillé : ni pause ni retour dans le lecteur, seuls le volume et le plein écran sont proposés.
- Filigrane mobile portant le numéro du billet.
- Fenêtre flottante qui conserve le filigrane, sur les navigateurs compatibles.
- Vérification de présence toutes les 20 secondes.

**Régie**
- Direct YouTube ou vidéo enregistrée diffusée de façon synchronisée, calée sur l'heure du serveur.
- Habillage publicitaire en L : trois passages automatiques, au quart, à la moitié et aux trois quarts.
- Ouverture et fermeture de l'accès à tout moment depuis l'administration.

### 3.4 Administration (`/admin`)

| Module | Possibilités |
|---|---|
| Tableau de bord | Direct actuel, présence des spectateurs, séances à venir, état de la clé Tick Africa |
| Événements | Ajout, modification, duplication, masquage, suppression, lien avec Tick Africa, capacité, « complet » forcé |
| Salles | Fiches, photos et cadrage, textes de la section « Les salles » |
| Directs | Configuration, fenêtre horaire, vidéo, ouverture de l'accès, filigrane, habillage, publication |
| Billets du direct | Recherche, libellé, révocation, déconnexion, export CSV |
| Paramètres | Clé Tick Africa et diagnostic des droits, URL de retour, Google Analytics, pixel Meta, affiche, supercode |
| Rapport | Vue d'ensemble, comparatif des événements, tarifs, codes promo, contrôle à l'entrée, moyens de paiement, export des commandes |

### 3.5 Suivi des ventes (`/ventes`)

- Page séparée avec son propre code, à confier à l'équipe sans ouvrir l'administration.
- Total et détail par séance, ventes par jour.
- Distinction entre les billets **mis en vente** et la **capacité** de la salle : taux de vente et taux de remplissage sont calculés séparément, et une valeur inconnue reste affichée comme inconnue.

### 3.6 Mesure d'audience et publicité

- Google Analytics 4 et pixel Meta, chargés **uniquement après accord** et absents de `/admin` et `/ventes`.
- Le code n'ajoute aucune donnée personnelle aux événements envoyés. La collecte automatique de clics et de contenu du pixel est désactivée.
- Étapes suivies : consultation, début de commande, achat.

> **Attention à la lecture des chiffres.** Les deux outils ne comptent pas l'achat de la même façon.
> - **Google Analytics** compte un achat seulement si le paiement est confirmé.
> - **Meta** compte un achat à la visite de la page de retour, **quel que soit l'état du paiement**. Les paiements annulés ou en attente peuvent y figurer, parfois avec une valeur nulle.
>
> Les conversions Meta sont donc probablement surévaluées. **Tick Africa doit servir de référence** pour les ventes et pour le calcul du retour publicitaire.

---

## 4. Spécificités techniques

### 4.1 Architecture

| Élément | Choix |
|---|---|
| Framework | Symfony 7.4, PHP 8.2 ou plus |
| Interface | Twig, Stimulus, Turbo, AssetMapper (sans étape de compilation Node) |
| Base de données | PostgreSQL via Doctrine, 9 migrations |
| Services externes | API Organisateur Tick Africa, YouTube, Google Analytics 4, Meta |
| Taille | Environ 15 500 lignes (PHP, Twig, JavaScript, CSS, tests) |
| Tests | 73 tests PHPUnit répartis dans 9 fichiers |

Organisation du code : `Billetterie/` (ventes et rapports), `Live/` (direct, accès, client Tick Africa), `Programme/` (événements), `Site/` (images et dates), `Controller/`.

### 4.2 Résistance aux pannes

- Les données d'un événement Tick Africa sont gardées 30 secondes en cache. En cas de panne, le dernier relevé connu (conservé jusqu'à 7 jours) reste affiché.
- Si la base ne répond pas, le dernier programme connu est utilisé, ou à défaut le programme d'origine. Les directs, eux, exigent la base.
- Chaque tentative de commande porte une clé d'idempotence, qui évite un second paiement si le formulaire est renvoyé.
- Les lectures en masse du rapport laissent une réserve de requêtes à la billetterie.

### 4.3 Sécurité et confidentialité

- Verrou unique sur toutes les adresses `/admin/*` : une nouvelle page ne peut pas être exposée par oubli.
- Supercode conservé sous forme d'empreinte bcrypt. Le changer ferme les anciennes sessions administrateur.
- Limitation des essais sur l'administration, `/ventes` et `/live`.
- Sessions inactives fermées après 2 h (administration) et 12 h (ventes).
- Clé Tick Africa saisie dans l'administration chiffrée en base.
- Protection CSRF des formulaires et des appels du lecteur.
- Pages sensibles non indexées par les moteurs de recherche.
- L'identifiant de la vidéo est absent du HTML et n'est transmis qu'à un spectateur autorisé.

**Limite à connaître :** les protections du direct sont **dissuasives**. Un spectateur autorisé et averti peut retrouver l'identifiant YouTube ou filmer son écran. Le filigrane aide à remonter à la source d'une fuite visible, mais ce n'est pas un système anti-copie (DRM).

---

## 5. Changements majeurs

### 5.1 Validation des billets du direct par Tick Africa (20 nov.)

- **Avant :** codes générés ou importés dans la base du site.
- **Après :** chaque code est vérifié auprès de Tick Africa, qui enregistre l'entrée.
- **Effet :** une seule source pour les billets, sans liste à transmettre manuellement.

### 5.2 Billetterie des salles intégrée au site (22 nov.)

- **Avant :** module Tick Africa intégré dans un cadre (iframe).
- **Après :** formulaire propre au site, commande créée par l'API, paiement chez Tick Africa.
- **Effet :** parcours maîtrisé, places restantes visibles, achat mesurable. Le diagnostic des erreurs de commande a été ajouté le même jour.

### 5.3 Programme administrable (24 nov.)

C'est la plus grosse refonte du projet (66 fichiers modifiés).

- **Avant :** séances, salles et direct fixés dans le code ou la configuration.
- **Après :** tables dédiées et écrans de gestion ; les données existantes ont été reprises par migration.
- **Effet :** dates, salles, directs et affiche se modifient sans développeur. C'est la base d'une réutilisation.

### 5.4 Simplification du bilan des ventes (24 nov.)

Après les versions du 23, la page `/ventes` a été nettement allégée.

### 5.5 Régie du direct (26 nov.)

Ajout de l'habillage en L et de la diffusion synchronisée d'une vidéo enregistrée. La saisie manuelle des heures d'habillage, introduite le même jour, a ensuite été remplacée par un placement entièrement automatique.

### 5.6 Accès au direct vendus par l'API (29 nov.)

- **Avant :** achat de l'accès au direct par le module intégré.
- **Après :** même formulaire que les places en salle ; l'ancien module a été supprimé.
- **Effet :** un seul parcours d'achat, et l'accès au direct présélectionné quand les salles n'ont plus de place en vente.

### 5.7 Autres évolutions

- Codes promo avec montant remisé pris en compte (29 nov.).
- Rapport complet par événement avec export (29 nov.).
- Mesure d'audience (24 nov.), puis pixel Meta et suivi des achats (25 nov.).

---

## 6. État du site au 30 novembre

### 6.1 Après les séances

D'après le code, si les événements restent publiés :

- les billets des séances passées apparaissent comme « Terminée » ou « Sold out », et la billetterie indique qu'aucune séance n'est à venir (ou que tout est complet) ;
- le compte à rebours affiche « La séance a commencé » et invite à suivre Podlab, une formulation peu adaptée après coup ;
- les textes de présentation parlent encore d'avant-première (« Vous le découvrez avant tout le monde ») ;
- le programme et les salles restent affichés.

Le site ne propose donc pas encore de véritable page d'après-événement. Le rendu en production reste à vérifier.

### 6.2 Tests automatiques

| Situation | Résultat |
|---|---|
| Code actuel, exécuté le 30 nov. | **56 réussis, 17 en échec ou en erreur** |
| Copie de travail avec les séances d'origine déplacées en 2027 | 71 réussis, 2 écarts |

Les 17 échecs viennent des **dates de novembre 2026 fixées dans le programme d'origine**, désormais passées. Les 2 écarts restants sont dus à la simulation elle-même (le 29 novembre 2027 est un lundi, les tests attendent un dimanche). Rien n'indique une régression fonctionnelle. Il faut toutefois rendre ces tests indépendants de la date du jour avant toute évolution.

---

## 7. Bilan chiffré à compléter

| Indicateur | 22 nov. Marina | 29 nov. Marina | 29 nov. Wologuèdè | Direct | Source |
|---|---|---|---|---|---|
| Billets vendus | | | | | `/admin/rapport` |
| Recette (FCFA) | | | | | `/admin/rapport` |
| Capacité et taux de remplissage | | | | sans objet | `/ventes` |
| Entrées contrôlées | | | | | `/admin/rapport` |
| Ventes avec code promo | | | | | `/admin/rapport` |
| Spectateurs connectés | sans objet | sans objet | sans objet | | `/admin/codes` |

| Acquisition | Valeur | Source |
|---|---|---|
| Visiteurs (ayant accepté la mesure) | | Google Analytics |
| Taux de passage de la visite à l'achat | | Google Analytics |
| Principales sources de trafic | | Google Analytics |
| Dépense publicitaire | | Gestionnaire de publicités Meta |
| Coût par billet réellement vendu | | Dépense Meta rapprochée des ventes Tick Africa |

Les visiteurs qui refusent les cookies n'apparaissent pas dans les statistiques d'audience.

---

## 8. Perspectives

### Option A : vitrine souvenir

Une page de remerciement avec photos, extraits, partenaires et liens vers les réseaux.

- **Intérêt :** peu coûteux, valorise l'événement auprès des sponsors.
- **Limite :** le travail technique n'est pas réutilisé.

### Option B : rediffusion ou vente à la demande

- **Intérêt :** revenu supplémentaire possible.
- **Points bloquants à lever :** le parcours d'achat du direct annonçait **explicitement qu'il n'y aurait ni rediffusion ni replay**. Une rediffusion modifierait cette promesse et demanderait une communication claire aux acheteurs. Elle suppose aussi de vérifier les droits avec l'artiste et les partenaires.
- **Technique :** à prévoir : un hébergement vidéo mieux protégé que YouTube, des droits d'accès avec durée de validité et un lecteur avec pause et reprise.

### Option C : plateforme « Podlab au cinéma » (recommandée si une suite est prévue)

Réutiliser le site pour les prochains spectacles, avant-premières ou enregistrements en public.

**Déjà réutilisable**
- Billetterie, codes promo, vente d'accès au direct.
- Gestion des événements, des salles, des directs et de l'affiche.
- Direct protégé, rapports, mesure d'audience.

**Encore lié à ce spectacle**
- Textes de l'accueil : accroche, concept, biographie de l'invité, public visé, contenu annoncé.
- Titre de la page, bande-annonce, photo de l'invité, image de partage.
- Image de l'habillage publicitaire (Tick Africa).
- Partenaires et coordonnées de contact.
- Programme d'origine et noms de variables propres aux séances de novembre.

**Travaux à prévoir**
1. Créer une notion de « spectacle » ou d'« édition » regroupant textes et médias, modifiable dans l'administration.
2. Donner une page à chaque édition et archiver les précédentes.
3. Rendre les partenaires et les habillages publicitaires configurables.
4. Retirer les valeurs de novembre 2026 du code.

**Estimation indicative :** 5 à 10 jours de développement, à préciser après cadrage.

### Recommandation

1. **Maintenant :** sécuriser, archiver et publier une page d'après-événement inspirée de l'option A.
2. **Décision sous un mois :** une nouvelle édition est-elle prévue ?
3. **Si oui :** engager l'option C. **Si non :** conserver la vitrine et désactiver les services devenus inutiles.

L'option B ne devrait être étudiée qu'après accord sur les droits et sur la communication aux acheteurs.

---

## 9. Recommandations

### 9.1 Urgent : sécurité

| # | Action | Pourquoi |
|---|---|---|
| 1 | **Révoquer la clé Tick Africa de production** dans leur back-office, puis en créer une nouvelle seulement si nécessaire | La clé figure dans `.env`, fichier versionné, depuis le commit `cf23b01` (29 nov.), envoyé sur GitHub. La retirer du fichier ne suffit pas : elle reste dans l'historique. La visibilité du dépôt (public ou privé) n'a pas été vérifiée. |
| 2 | Placer la nouvelle clé dans l'administration ou dans `.env.local` | Ces emplacements ne sont pas versionnés. Une clé saisie dans l'administration remplace celle de l'environnement : vérifier aussi celle qui y est enregistrée. |
| 3 | Vérifier dans Tick Africa qu'aucune commande ou validation anormale n'a eu lieu depuis le 29 | Détecter un usage non autorisé. |
| 4 | **Changer le code de `/ventes`**, le choisir long et le définir hors du dépôt | Le code actuel ne fait que 4 caractères et il est versionné. |
| 5 | Changer le supercode et revoir les personnes qui y ont accès | Bonne pratique après un événement. |

### 9.2 Cette semaine : clôture

- **Exporter et archiver** les commandes (`/admin/rapport`) et la liste des billets du direct, dans un espace à accès restreint. Le détail des commandes n'est gardé en cache que 90 jours, et ce cache ne constitue pas une archive.
- **Sauvegarder** la base de données et les images ajoutées depuis l'administration (dossier `var/`), puis tester la restauration.
- **Remplir le bilan** de la section 7.
- **Passer la vidéo YouTube en privé** ou la supprimer après avoir gardé une copie. Fermer le direct sur le site ne ferme pas la vidéo sur YouTube.
- **Mettre en ligne la page d'après-événement :** remerciement, retrait des appels à l'achat et de la mention d'avant-première, liens vers les réseaux. Masquer les événements depuis l'administration retire déjà les séances, le programme et les salles, mais les textes de présentation demandent une modification du code. Avant de les masquer, noter que `/ventes` continue de suivre les événements dont le bilan est activé.
- **Couper les campagnes Meta** encore actives, puis retirer le pixel s'il ne sert plus.
- **Vérifier les remboursements et réclamations** en attente.

### 9.3 Dans le mois : qualité et conformité

- **Tests :** utiliser des dates relatives ou une horloge simulée, puis automatiser leur exécution à chaque envoi sur GitHub.
- **Pages légales :** aucune page de mentions légales, de politique de confidentialité ou de conditions de vente et de remboursement n'a été trouvée dans les gabarits. Les ajouter et faire vérifier les obligations applicables au Bénin, notamment auprès de l'APDP.
- **Données personnelles :** le libellé d'un billet du direct peut contenir le nom de son titulaire. Fixer une durée de conservation, puis supprimer ou anonymiser les données.
- **Mesure Meta :** pour la prochaine campagne, ne compter l'achat qu'après confirmation du paiement, idéalement avec un envoi depuis le serveur.
- **Documentation :** ajouter un README et une procédure de déploiement, de sauvegarde et de jour d'événement. Le dépôt n'en contient pas.
- **Dépôt :** les originaux de la bande-annonce et de l'affiche (dossier `sources/`, environ 70 Mo) sont encore suivis par Git alors que le dossier est censé être ignoré. Les retirer du suivi après les avoir sauvegardés ailleurs.
- **Maintenance :** contrôler régulièrement les dépendances (`composer audit`). Ce contrôle n'a pas été effectué pour ce rapport.

### 9.4 Pour une prochaine édition

- **Garder le contact :** proposer un formulaire « Prévenez-moi de la prochaine édition », avec un accord explicite. Le tunnel d'achat actuel ne prévoit pas cet accord pour des communications futures.
- **Geler le code avant le jour J**, au moins 48 h à l'avance. Pour cette série, la vente des accès au direct a été refondue le matin même des séances du 29.
- **Répéter le direct** en conditions réelles : achat, code, changement d'appareil, connexion lente, habillage, mobile.
- **Surveiller** les erreurs et la disponibilité, avec une alerte pendant les ventes et le direct.
- **Prévoir une assistance** pour les codes refusés, avec une procédure et une personne désignée.
- **Tester la charge** avant un direct à forte audience, en particulier les vérifications de présence envoyées toutes les 20 secondes.
- **Choisir l'hébergement vidéo** selon la valeur du contenu : YouTube convient à une protection dissuasive, un service avec DRM à une protection plus forte.

---

## Annexe : repères techniques

### Adresses principales

| Adresse | Rôle |
|---|---|
| `/` | Accueil et billetterie |
| `/billetterie`, `/billetterie/merci` | Commande et retour de paiement |
| `/live` | Direct en ligne |
| `/ventes` | Bilan des ventes |
| `/admin` | Administration |
| `/admin/rapport` | Rapport complet et export |

### Commandes

| Commande | Rôle |
|---|---|
| `php bin/console app:live:supercode` | Générer un supercode |
| `php bin/console app:tickafrica:events` | Lister les événements Tick Africa |
| `php bin/console app:tickafrica:event <uuid>` | Détailler un événement |
| `php bin/console app:tickafrica:check` | Vérifier un billet |
| `php bin/phpunit` | Lancer les tests |
