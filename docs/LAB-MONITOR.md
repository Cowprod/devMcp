# Lab Monitor

La carte, les mesures, l’inventaire et les plans partagent les équipements de `T_EQUIPMENT`. Les fiches liées à devMCP conservent leur identifiant et le lien au registre `T_MACHINE`. Les zones décrivent le lieu et les relations décrivent les liens techniques. Les deux se modifient indépendamment.

## Déploiement

- `deploy/lab-monitor/upgrade-inventory.sh SOURCE [INVENTAIRE_PRIVÉ_JSON]` sauvegarde les tables concernées et la configuration nginx, applique les ajouts SQL, vérifie la projection avec le compte web et active la version. L’import initial est transactionnel et réservé à un inventaire géographique vierge. Les vraies données d’import restent sur le domaine privé.
- `lab-monitor-proxmox.example.php` décrit la configuration privée du collecteur Proxmox. Utiliser un jeton séparé avec les seuls droits `Sys.Audit` et `VM.Audit`, l’AC de l’hyperviseur et le nom de son certificat. La configuration associe une ressource Proxmox et son nom vérifié à un identifiant d’équipement. Installer puis activer le timer fourni sur le serveur de collecte.
- Accorder `VM.Audit` sur `/vms`, et non VM par VM : la carte affiche toutes les VM et tous les conteneurs visibles par ce jeton, hors modèles, sous leur hyperviseur réel. Une fiche suit la VM qui porte le nom Proxmox configuré : une VM allumée prime sur une copie arrêtée, puis l’emplacement déclaré prime. En cas d’égalité ailleurs, aucune n’est choisie. Les VM sans fiche apparaissent avec leur numéro et ne créent rien dans l’inventaire. Lorsqu’un hyperviseur ne répond plus, son dernier contenu connu reste affiché à l’état inconnu.
- Les vCPU et la mémoire affichés sont ceux attribués par Proxmox. Le pourcentage de mémoire vient de l’agent lorsqu’il y en a un, et se rapporte alors à la mémoire vue par le système.
- `deploy/lab-monitor/upgrade-proxmox-guests.sh SOURCE` met en service ces seuls fichiers, sans changement de schéma, et remet la version précédente si la bascule échoue.
- `deploy/lab-monitor/upgrade-views.sh SOURCE` met en service les pages de Lab Monitor, leur menu, leur thème, la page de connexion et le moteur d’alertes avec les adresses nginx, ajoute les règles d’alerte manquantes, refuse de remplacer un fichier qui ne vient pas de l’historique du dépôt, vérifie que chaque page répond et remet la version précédente en cas d’échec.
- Ce script met en service le dernier commit du dépôt `SOURCE`. Sans `--system`, il refuse de changer les adresses nginx ou les règles d’alerte. `install-deploy-command.sh SOURCE`, lancé une fois avec `sudo`, en installe une copie appartenant à root dans `/usr/local/sbin/lab-monitor-deploy` et permet au propriétaire du dépôt de lancer cette seule forme sans mot de passe. `--remove` retire l’autorisation.
- La collecte sur un agent existant peut s’exécuter séparément du traitement des tâches. Le timer Linux appelle le script livré dans l’agent. Sur macOS, `configure-macos-telemetry.php` utilise le lanceur déjà associé à l’agent pour configurer son ordonnanceur. Les deux partagent les identifiants, l’état et le verrou de collecte de l’agent.
- L’accès web utilise HTTPS. La politique privée `lab-monitor-zerotier.php` autorise la lecture de la carte, des vues Réservoirs et 3D, de leur flux SSE commun et des alertes sans session depuis la plage configurée et sur l’adresse d’écoute ZeroTier. L’inventaire, l’édition et les autres pages utilisent la session d’administration. Un jeton CSRF protège les écritures. Les jetons d’édition sont chiffrés et les identifiants de la carte sont des pseudonymes stables.

## Exploitation

- **Disposition** mémorise les panneaux, leur ordre, la densité, les filtres d’affichage et le zoom dans le navigateur. La grille s’adapte à la largeur disponible.
- Toutes les pages partagent l’en-tête `top.php`, le thème `lab-theme.css` (couleurs et composants Bootstrap, en clair et en sombre) et `lab-theme.js`, qui suit le réglage de l’appareil puis le choix du bouton. Une page déclare ses feuilles dans `$aLabStyles` et son indicateur de flux dans `$sLabLive`. Une nouvelle couleur s’ajoute dans `lab-theme.css`, jamais dans une page.
- **Réservoirs** (`/lab-monitor/reservoirs`) dessine chaque hyperviseur à l’échelle de sa mémoire ou de ses threads, avec les ressources attribuées et utilisées par VM, les zones, la collecte, les branchements et les tâches. La simulation d’une nouvelle VM garde 2 Gio pour Proxmox et n’écrit rien.
- **3D** (`/lab-monitor/3d`) représente les sites, les zones imbriquées et les mêmes flux que la carte. La hauteur d’une VM suit sa mémoire et sa profondeur ses vCPU. Le glissement tourne la maquette, puis la déplace une fois zoomée ; un bouton permet de choisir. Les VM arrêtées ou non suivies sont posées au pied de leur hyperviseur. Ces deux vues lisent le flux SSE de la carte, sans bibliothèque supplémentaire.
- Les plans vierges sont associés à un site ou une zone. L’utilisateur place les équipements. Les positions, dimensions et rotations sont stockées côté serveur.
- Les relations déclarées, les tâches et les réceptions HTTPS ont des tracés distincts. Les compteurs des interfaces virtuelles Proxmox donnent un débit agrégé par VM. Ces taux ne permettent pas de déduire des pairs réseau. L’animation d’une tâche correspond à un état pris en charge ou en cours. L’animation de collecte correspond à un envoi authentifié récent.
- Le journal rapproche les événements de collecte, les tâches et les écritures historisées. Les alertes sont décrites ci-dessous.
- **Alertes** : `AlertMonitor` évalue les règles de `T_ALERTRULE` à chaque collecte. Une règle sans équipement vaut pour tous. Les opérateurs sont `heartbeat` (agent muet), `host_silent` (hyperviseur muet, ignoré s’il l’est depuis plus d’un jour à l’ouverture), `disk_free_pct`, `host_memory_pct` (hyperviseurs seulement) et `temp_celsius`. `ALR_N_DURATION` est la durée minimale en secondes avant l’ouverture. Les mesures de Proxmox servent quand la machine n’a pas d’agent, et seule une mesure de moins de trois minutes est jugée. Une marge évite qu’une valeur proche du seuil ouvre et ferme l’alerte sans arrêt. La valeur affichée suit la dernière mesure. Un équipement en maintenance n’ouvre pas d’alerte. Un hyperviseur muet sans alerte ouverte reste signalé comme absent, en gris et hors du compteur.
- **Sauvegardes Proxmox** : le collecteur lit toutes les 5 minutes les tâches `vzdump` des 8 derniers jours avec son jeton existant. `pve_backup_fail` signale un échec pendant 26 heures, `pve_backup_age` l’absence de réussite depuis 36 heures (ignorée si l’hyperviseur est allumé depuis moins de 36 heures).
- **aaPanel** : `devmcp-lab-aapanel.timer` lit toutes les 10 minutes chaque serveur déclaré dans la configuration du MCP aaPanel, sous le compte `mcp-aapanel`, et publie `/run/devmcp-lab-aapanel/panels.json` sans clé, commande ni URL complète. Un panneau ajouté à cette configuration est suivi sans autre réglage ; son équipement est reconnu par ses adresses IP. Règles : `cert_expired`, `cert_days` (15 jours), `panel_backup` (échec ou retard), `panel_cron` (échec des autres tâches), `panel_silent` (aucune lecture complète depuis une heure). Un site ou une tâche arrêtés sont ignorés. L’échec d’une tâche est celui qu’affiche aaPanel, qui cherche des mots d’erreur dans son journal. `install-aapanel-reader.sh SOURCE` installe ce lecteur avec `sudo`.
- **Reverse proxy** : les destinations lues dans aaPanel deviennent des liaisons `proxy` lorsque leur adresse appartient à une seule machine connue. Une destination locale au panneau ou inconnue n’est pas tracée. Les adresses des VM sans agent Lab Monitor viennent de l’agent invité Proxmox, relues une VM à la fois toutes les 10 minutes ; le rôle du jeton a besoin pour cela de `VM.GuestAgent.Audit`, en lecture seule.
- La cloche de l’en-tête lit `/lab-monitor/alerts` sur toutes les pages. La carte, Réservoirs et la 3D marquent aussi la machine concernée. `lab-alerts.js` porte la formulation commune.
- Les modifications métier et les déplacements utilisent `historiseTable()`. L’archivage protège les références de l’inventaire et conserve les lignes. Une insertion complète est nécessaire pour les lignes avec clés étrangères ou champs requis dès l’insertion, notamment zone, relation et position de plan. Les observations, mesures et événements techniques sont stockés dans la base télémétrique avec la politique de rétention du Lab.

## Traçabilité de création

- Toutes les tables de `devmcp_telemetry` ainsi que le registre technique `T_DEVICEENROLLMENT` portent une date et une signature de création Cowprod. Les connexions applicatives utilisent UTC. Les mesures brutes identifient le collecteur authentifié ou le service qui a écrit le relevé. Les autres écritures techniques utilisent l’identité du service responsable. Les modifications métier conservent leurs signatures et leur historisation.
- `MTS_DT_SAMPLE` est l’instant du relevé. `MTS_DT_CREATION` est l’instant de sa première insertion sur TouchDeck. Un renvoi ne change ni l’instant de création ni la signature. `HBT_DT_RECEIVED` indique la dernière réception et continue d’évoluer. Le début d’un agrégat et la date de création de son agrégat sont également distincts.
- Les dates de création inconnues avant la migration restent à `NULL`. Les dates d’ouverture des alertes, des événements du moteur d’alertes et de demande d’enrôlement sont reprises car elles étaient attribuées par le serveur à l’insertion. Les signatures anciennes inconnues restent à `NULL`.
- Les mesures et observations restent des données techniques, avec la rétention existante et sans historisation des lignes par `historiseTable()`. Les tables techniques portent aussi une clé primaire `XXX_N_ID`, ainsi que `XXX_N_MID`, `XXX_DT_SUPPRESSION` et `XXX_CH_SUPPRESSION`. Ces trois champs restent inutilisés par les collecteurs et la rétention. Les clés d’équipement, de série, de fenêtre et d’installation conservent leurs contraintes d’unicité. Les colonnes de structure ajoutées à l’observation Proxmox sont explicitement sélectionnables et exclues des listes implicites de colonnes pour préserver les anciennes écritures lors d’un rollback.

## Fréquences

Le serveur local et Proxmox échantillonnent avec une cadence cible de dix secondes. Sur les agents, un ordonnanceur dédié permet la même cadence lorsqu’il est installé. L’espace disque et l’inventaire matériel sont vérifiés avec une cadence nominale d’une minute. La page de carte actualise son affichage via SSE toutes les cinq secondes.

### Mesures des machines et des NAS

Les agents fournissent l’activité GPU et les températures lorsque le pilote ou le système expose les compteurs. Proxmox peut relever la température hôte avec un compte SSH dédié, une empreinte épinglée et une clé limitée à la commande de lecture des sondes. Les VM gardent les relevés de leur propre agent lorsqu’il y en a un. Sur macOS, la RAM utilisée suit le relevé PhysMem de top et l’activité GPU utilise le pilote Apple lorsque le compteur est présent.

Le fichier privé `lab-monitor-network.php` associe les équipements sans agent à des contrôles TCP explicitement configurés. Le test se limite aux adresses résolues dans le sous-réseau déclaré. Il fournit l’adresse et la joignabilité du service. La mesure du débit d’un NAS requiert les compteurs d’une interface du NAS ou du port du switch correspondant.

L’inventaire des interfaces prévoit le nom d’interface, la source du débit, le switch et son port. Ces champs servent à préparer le raccordement d’une source. Les équipements sans configuration de collecte gardent leur état réseau existant.

### Consultation de la carte dans MCP

`lab_monitor_read` est enregistré sur le tunnel MCP quand la publication privée du Lab est installée.
Commencer par `{"section":"overview"}` pour lire l’arborescence et les identifiants de carte.
Les sections `equipment`, `relations`, `jobs`, `traffic`, `events` et `alerts` peuvent
être filtrées par identifiant ou nom d’équipement et paginées avec `next_offset`.
Les mesures conservent leurs horodatages. `stale` indique que la publication a plus de 45 secondes.
`traffic` désigne la collecte HTTPS du Lab et les compteurs d’interfaces figurent dans `equipment`.

Le timer `devmcp-lab-mcp-snapshot.timer` publie atomiquement la même topologie que le tableau de bord,
avec un accès en lecture pour le compte du tunnel, toutes les quinze secondes environ.
Les jetons des formulaires web et les coordonnées GPS restent dans le périmètre web.
Les liens publiés sont limités à leur adresse sans paramètres ni fragment.

Les sections `checks` et `views` donnent les tests et les vues pour écrans.

## Tests : ping, port et URL

Chaque équipement peut avoir plusieurs tests (Inventaire, rubrique Tests) : `ping`, port TCP (SMB, NFS, SSH…) ou URL.
Ils partent du serveur du lab, toutes les minutes par défaut. Une alerte s’ouvre après deux échecs de suite,
et une autre quinze jours avant l’expiration d’un certificat. Les redirections ne sont pas suivies : 200 à 399 convient,
sauf code ou texte attendu. Les tests d’un équipement remplacent celui du fichier privé `lab-monitor-network.php`.
Un équipement en stock, déconnecté ou prévu n’est pas testé.

## Modifications par MCP

`lab_monitor_save` crée ou met à jour des lieux, zones, machines, tests et vues ; `lab_monitor_archive` les archive sans rien effacer.
Jusqu’à cinquante éléments par appel, enregistrés ensemble ou pas du tout. Le même appel répété ne crée pas de doublon.
Le compte du tunnel n’a aucun accès à la base : la demande passe par `/run/devmcp-lab-operator.sock`,
où `bin/devmcp-lab-operator` applique les contrôles et l’historique de l’inventaire (auteur `mcp:lab-monitor`).

## Vues pour écrans dédiés

La page Écrans compose des vues (lieux, zones, machines, tests, services) et donne un lien à chacune.
Ce lien s’ouvre sans connexion et sans session. Il montre les noms, les états, les jauges et les alertes, mais aucune adresse ni fiche.
« Changer le lien » coupe immédiatement l’ancien.

`deploy/lab-monitor/nginx-view.conf` ouvre pour cela un port séparé, `8790`, sur l’adresse ZeroTier : rien d’autre que les vues n’y répond.
Le reverse proxy de `view.archive.cowprod.net` doit viser `http://<adresse ZeroTier>:8790`. Une autre adresse publique se règle avec `view_url`
dans `/etc/devmcp-admin/lab-monitor.php`.

## Installation des tests, de MCP et des écrans

`sudo bash deploy/lab-monitor/install-checks.sh SOURCE` crée les tables, met le code en service, installe les services et ouvre le port des vues.
`--remove` les arrête sans effacer les fiches. Les outils MCP arrivent ensuite avec la mise à jour de devMCP depuis `main`.
