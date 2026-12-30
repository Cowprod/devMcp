# Projets Cargo sur agent

L’agent doit être actif, à jour, avec hébergement autorisé et déploiement activé.
Les actions compilent et exécutent du code, y compris les scripts de construction Cargo.
Réserver ces permissions aux projets de confiance. Sur macOS le processus utilise
le compte du LaunchAgent. La copie de travail ne constitue pas un bac à sable.
Sur Linux le service transitoire utilise DynamicUser et requiert des sources lisibles,
PHP CLI avec pcntl et une chaîne Rust système.

## Rattachement facultatif

```json
{"project":"demo","machine":"Mini","workspace_path":"/Volumes/SSD1TO/devmcp-projects/demo","manifest_path":"tools/demo/Cargo.toml","confirmation":"ATTACH_LOCAL"}
```

Appeler `project_attach_local` avec cet objet. Seul manifest_path est facultatif
(Cargo.toml). Le dossier doit exister directement dans la racine autorisée et porter
le nom du projet. Attendre le succès de job_status. En cas d’erreur corriger le
manifeste et répéter le rattachement au même emplacement. Aucun clone, sync
ou déploiement sur le dossier rattaché. Pour un projet Git déjà géré, utiliser
directement les actions sur la révision synchronisée.

## Contrat MCP

`action_list(project, deployment_id?)`, `action_describe(project, action, deployment_id?)`,
`action_start(project, action, arguments={}, deployment_id?)`. Préciser le deployment_id
lorsqu’il existe plusieurs instances.

| action | arguments facultatifs |
| --- | --- |
| rust.capabilities | aucun |
| rust.build | manifest_path, package, profile, target, timeout, workspace |
| rust.check | manifest_path, package, profile, target, timeout, workspace |
| rust.test | manifest_path, package, profile, target, timeout, workspace, args |
| rust.run | manifest_path, package, profile, target, timeout, bin, args |
| usb.inventory | aucun |
| audio.inventory | aucun, macOS uniquement |

manifest_path est relatif à la racine et se termine par Cargo.toml. Par défaut,
utiliser le manifeste rattaché ou Cargo.toml. package et bin sont des noms Cargo.
workspace est un booléen (false par défaut) exclusif de package. profile vaut debug
ou release (debug par défaut). target est un triplet installé, hôte par défaut.
timeout est un entier de 1 à 480 secondes, 300 par défaut, compilation comprise.
args est un tableau de chaînes transmis sans shell au binaire ou au harnais de tests.

```json
{"project":"demo","action":"rust.run","arguments":{"package":"demo","bin":"demo","args":["--version"],"timeout":60}}
```

Suivre `job_status(job_id)` jusqu’à un état final. Examiner result.data, exit_code
(124 en cas de timeout), timed_out, stdout et stderr. `job_output(job_id)` fournit
la fin des sorties. `artifact_list(job_id)` liste les journaux complets, les produits
de rust.build ou inventory.json. `artifact_get(job_id, artifact, offset=0, length=24576)`
retourne un autre job. Décoder result.data.data en base64, continuer à next_offset
jusqu’à eof, puis vérifier sha256.

Sur le Mini, l’agent ajoute $HOME/.cargo/bin au PATH, utilise /Volumes/SSD1TO/devmcp/rustup
et sépare cargo, target, tmp et les artefacts par déploiement sous
/Volumes/SSD1TO/devmcp/native. Les sources sont copiées sans .git, node_modules ni
target. Les liens symboliques sont refusés. Les inventaires nécessitent cc et,
pour USB, les en-têtes libusb. Le lecteur ne prend aucune interface et ne change
aucune configuration. Core Audio utilise les propriétés de lecture du système.

## Livraison et arrêt

Les agents qui négocient project_delivery=1 reçoivent une proposition sans
consommer le job. Seule la confirmation project-accept autorise l’exécution.
Si sa réponse est perdue, le même processus répète sa confirmation avec le
même identifiant de tentative. En cas d’échec persistant, le reçu local signale
la livraison incertaine sans relancer la commande. Les anciens agents restent
compatibles avec le protocole précédent.

Le stade received indique que l’agent a répondu. Sur macOS, les tâches natives
signalent ensuite leur démarrage et le processus Cargo transmet sa progression
environ toutes les dix secondes. Les appels de progression ont un délai de deux
secondes. job_cancel retire immédiatement une tâche en attente. En exécution,
attendre la confirmation de l’arrêt. À la prochaine interrogation de la file,
un bail natif expiré sans résultat devient expired et la commande ne redémarre
pas automatiquement. Une expiration ne prouve pas que le programme s’est arrêté.

## Écriture dans un dossier rattaché

Utiliser \`workspace_upload_remote(project, path, offset, size, sha256, data, deployment_id?, overwrite=false)\`.
Choisir le déploiement actif disposant de la capacité d’hébergement. Le chemin
relatif doit viser un fichier ordinaire dans un répertoire existant et autorisé.
Les liens, les métadonnées réservées et les chemins sortant du workspace sont refusés.

Transmettre au plus 24 576 octets par bloc, encodés en base64. Donner la taille
en octets et le SHA-256 hexadécimal minuscule du fichier complet. Commencer à
l’offset 0. Attendre \`job_status(job_id)\` avant chaque bloc et utiliser
\`result.data.next_offset\`. Vérifier \`committed=true\` et le SHA-256 du reçu final.
En cas de refus avant envoi, lire l’erreur MCP. Après mise en file, consulter
\`result.error\` du job.

Un remplacement exige \`overwrite=true\` sur chaque bloc. Sans cette option,
un fichier existant reste intact. Un dernier bloc identique déjà publié est
acquitté sans réécriture. La publication est atomique après contrôle de la taille
et du SHA-256. En cas de somme incorrecte, recommencer à zéro.
