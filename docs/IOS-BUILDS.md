# Builds iOS avec l’agent macOS

Un Mac inscrit dans devMcp conserve les mêmes capacités d’hébergement statique,
PHP et Node que les agents Linux. Il expose également `ios.capabilities` et
`ios.build`, par `action_start` sur un projet affecté à ce Mac.

## Préparation d’un nouveau Mac

L’installation de l’agent prépare ses dépendances PHP/Node. Pour iOS, installer
séparément **Xcode complet**, le lancer une fois et terminer son installation,
puis sélectionner sa version avec `xcode-select` si nécessaire. Les Command Line
Tools seuls ne suffisent pas. Aucune présence préalable d’Xcode, de SDK ou de
certificat n’est supposée. `ios.capabilities` indique les outils effectivement
trouvés ; les erreurs de compilation restent explicites.

Dans Xcode → Settings → Accounts, connecter le compte développeur puis créer
un certificat **Apple Development** dans l’équipe choisie. La clé privée reste
sur le Mac. Une première signature peut demander l’autorisation d’accès au
trousseau dans sa session graphique. Les appareils doivent déjà être enregistrés
dans l’équipe Apple ; l’agent ne les enregistre pas automatiquement.

## Configuration dans le dépôt

Ajouter `.devmcp/ios.json` :

```json
{"kind":"project","path":"App.xcodeproj","scheme":"App","configuration":"Release"}
```

Pour un workspace, utiliser `"kind":"workspace"` et le chemin `.xcworkspace`.
Le projet/schéma doit être versionné et directement compilable par Xcode. La préparation Cordova est disponible avec `kind=cordova` (ci-dessous). Les
étapes propres à Flutter ou React Native ne sont pas générées implicitement.
Les limites habituelles du paquet de sources devMcp restent applicables ; ne pas
versionner DerivedData, les IPA ou les archives Xcode. Les dépendances Swift
Package Manager sont résolues par Xcode. L’exemple `examples/ios-smoke` est une
petite app SwiftUI directement compilable.

## Appels MCP

Après `project_create` sur le Mac et confirmation du job de création :

```json
{"project":"mon-app","action":"ios.capabilities"}
```

Build simulateur explicitement non signé :

```json
{"project":"mon-app","action":"ios.build","arguments":{"target":"simulator","commit":"<SHA Git complet>"}}
```

IPA pour des appareils enregistrés :

```json
{"project":"mon-app","action":"ios.build","arguments":{"target":"device","commit":"<SHA Git complet>","team_id":"<Team ID Apple de 10 caractères>","method":"debugging"}}
```

`team_id` peut aussi être fixé dans `ios.json`. Le mode d’export est `debugging`
par défaut ; `release-testing` demande les certificats/profils de distribution
appropriés. Aucun échec de signature ne déclenche un build simulateur de secours.

Suivre le job avec `job_status` / `job_output`. Le Mac envoie des signaux de vie
pendant Xcode. Les sorties de compilation sont conservées sous
`ios-builds/<job>/build.log` dans son workspace ; la fin du journal figure dans
le résultat ou l’erreur. Les builds sont séparés des sources et du site hébergé.
Un même job terminé réutilise son résultat ; un build interrompu exige un nouveau
job pour éviter de présenter une archive incomplète comme terminée.

## Livraison HTTPS et installation

Le résultat contient la taille, le SHA-256, le type de build, `download_url` et
`build_url`. L’agent transmet l’archive par blocs authentifiés sur le protocole
HTTPS existant. Le serveur vérifie la taille et le SHA-256 avant de publier un
lien. Limite d’un artefact : 256 Mio. L’administration affiche les derniers builds
dans l’onglet Projets. Le lien donne accès uniquement au build correspondant.

Un build simulateur produit un ZIP pour le simulateur, jamais une IPA présentée
comme installable sur un téléphone. Un build appareil produit l’IPA signée et
une page proposant le manifeste d’installation `itms-services`.

L’iPhone/iPad doit être connecté au réseau ZeroTier, faire confiance au certificat
HTTPS du serveur central et, pour une version de développement, avoir le mode
développeur activé. Utiliser une IP ZeroTier en HTTPS est possible avec un certificat
contenant cette IP ; le certificat du lab doit être installé puis explicitement
approuvé sur chaque appareil. La génération d’une IPA ne prouve pas à elle seule
que son installation et son lancement sur un appareil physique ont été validés.

Le serveur HTTPS utilise un certificat de serveur distinct de la racine installée
sur les appareils : SAN de type IP, `extendedKeyUsage=serverAuth`, clé RSA 3072 bits
et chaîne signée par la racine existante. La migration automatique préserve le
fichier `/devmcp-ca.crt` octet pour octet ainsi que les empreintes d’enrôlement.
Elle sauvegarde la configuration nginx, la valide avant rechargement et conserve
un retour arrière. Les agents déjà enrôlés et les profils iPhone existants
continuent d’utiliser la même racine.

## Projets Cordova

L’action reste `ios.build`. Dans `.devmcp/ios.json`, indiquer explicitement :

```json
{"kind":"cordova","path":".","scheme":"App","configuration":"Release","web_build_script":"build:web","verify_script":"verify:ios"}
```

`path` désigne le dossier Cordova dans le dépôt (`.` ou, par exemple, `app`).
`scheme` est le schéma Xcode généré par la version de cordova-ios du projet :
Cordova iOS 8 utilise `App`. Le runner exige l’unique `.xcworkspace` généré par
la préparation, sans choisir un projet différent en cas d’échec.

Versionner `config.xml`, `package.json`, `package-lock.json`, `www/`, les hooks,
les scripts de vérification et les plugins locaux. Déclarer `cordova` et
`cordova-ios` dans les dépendances npm, et `ios` dans `cordova.platforms`.
Les plateformes, plugins npm et dépendances sont restaurés à partir de ces
sources. Ne pas versionner `node_modules/`, `plugins/` ni `platforms/ios/`.

Le build copie le dépôt dans son propre dossier de travail, préserve les modes
exécutables et exécute `npm ci --include=dev --engine-strict`, l’éventuel script
`web_build_script`, puis `cordova prepare ios` avec le CLI local verrouillé.
Les hooks Cordova restent actifs. L’éventuel `verify_script` s’exécute après la
préparation : son échec arrête le build avant Xcode. Les deux noms de scripts
réfèrent à des entrées de `package.json` ; ils sont facultatifs.

Node et npm viennent de l’installation de l’agent. Le PATH est fourni
explicitement, sans dépendre d’un profil de terminal. Si CocoaPods manque,
l’agent l’installe avec le Homebrew de ce Mac. Une incompatibilité de versions,
un conflit de plugins ou un hook en erreur reste une erreur explicite, sans
substitution de version ni compilation d’une ancienne plateforme générée.

Xcode compile ensuite le workspace, puis la signature et la livraison HTTPS
suivent le même parcours que les projets natifs. Les sources Git et les autres
plateformes du dépôt ne sont pas modifiées par le runner. Les actions Android
existantes, notamment la préparation MultiCam, gardent leur fonctionnement.
L’exemple `examples/cordova-ios-smoke` valide le script web, un hook
`after_prepare`, le plugin natif Device et une compilation réelle.

## Déclaration des capacités dans l’admin

Dans Machines, le formulaire de création et la fiche de chaque machine proposent
les switchs « Hébergement web », « Builds Cordova Android » et « Builds iOS /
Cordova iOS ». La ligne locale TouchDeck possède également sa fiche de capacités,
sans créer un agent distant fictif. Les modifications sont persistées et auditées.

Les switchs déclarent les usages autorisés ; ils n’installent pas de SDK et ne
constituent pas une preuve de compilation. iOS est réservé à macOS. Les nouveaux
builds iOS et les déploiements web distants respectent ces choix, ainsi que les
actions locales Android existantes `android.build*`. Les diagnostics restent
accessibles. Désactiver un switch ne coupe pas un service déjà lancé et ne déplace
pas les builds sur une autre machine.

La migration conserve l’hébergement existant et les builds iOS déjà proposés aux
Macs, ainsi que les actions Android locales déjà déclarées dans les projets SQL.
Pour les autres machines, Android reste désactivé jusqu’à déclaration explicite. Un switch Android
n’installe pas Java ni le SDK : l’agent doit être à jour et les outils explicitement
configurés dans le projet avant compilation.
Un nouveau Mac ne reçoit aucune autorisation iOS ou Android implicite.

## Backend et applications dans le même dépôt

`examples/mobile-counter` regroupe un backend Node (`server.js` et `backend/`)
et une application Cordova (`mobile/`). Déployer le backend sur la machine du
projet, puis appeler `ios.build` et `android.build` avec le même commit exact.
`backend_required=true` impose un backend actif à cette révision ; son URL réelle
est transmise au script web par `DEVMCP_BACKEND_URL`, dans la copie de build.

Sur un agent macOS avec Android déclaré, `android.build` exige `commit` et produit
un APK debug signé et vérifié par `apksigner`. `.devmcp/android.json` fixe le dossier
Cordova, `java_home`, `sdk_root`, `gradle` et `build_tools`, sans supposer leur
installation. `~/` désigne le compte de l’agent. Les autres versions ne sont pas
substituées en cas d’échec. Le pipeline iOS conserve l’équipe explicitement choisie.
Les agents Linux conservent leurs actions Android locales existantes ; le runner
Android distant ajouté ici s’exécute sur les agents macOS.

Les deux builds empruntent le transport d’artefacts HTTPS existant. Le serveur lie
l’upload au job, à sa machine, sa plateforme et son commit. Les anciens liens iOS
restent valides ; Android dispose d’un lien `mobile_artifact` avec un téléchargement
APK. Chaque résultat MCP retourne `build_url`, `download_url`, taille et SHA-256.
Le fichier atomique `mobile-artifacts/releases.json` du workspace conserve les
liens iOS/Android ; le service Node le lit via `MOBILE_RELEASES_FILE` pour afficher
sa propre page de distribution. Il ne dépend pas d’un déploiement supplémentaire.

L’action déclarée `machine.capabilities.set` du projet `devmcp-admin` permet aussi
d’enregistrer les trois switchs via MCP, avec l’ID exact de la machine et trois
valeurs `on`/`off`. Elle utilise la même validation et le même journal que l’admin.

## Android local sur le serveur central Linux

Les nouveaux projets locaux créés par `project_create` possèdent l’action standard
`android.build` (`commit` obligatoire), en plus de leur hébergement web. Les projets
locaux déjà provisionnés sont mis à jour sans remplacer les actions Android propres
aux anciens projets, notamment MultiCam. Le switch Android de la machine locale
reste vérifié au démarrage de chaque build.

Dans `.devmcp/android.json`, utiliser `"toolchain":"machine"` pour sélectionner
explicitement le profil installé `/etc/devmcp/android-runtime.php`, sans mélanger
ce choix avec des chemins Java/SDK/Gradle du projet. L’installation du runtime ne
s’effectue que si Android est déclaré actif. Les dépendances Cordova restent locales
au projet et verrouillées par `package-lock.json` ; aucune installation globale de
Cordova n’est nécessaire. Gradle 8.14.2 est installé séparément avec son SHA-256 fixé.

Le build s’exécute comme le worker devMcp, à partir d’un snapshot Git vérifié, dans
`/var/lib/devmcp/mobile-builds`. L’APK est signé, contrôlé et publié en HTTPS par un
stockage local distinct ; les liens distants du mini sont conservés. L’exemple
`examples/touchdeck-android` valide aussi le backend Node du même projet. Le contexte
du processus réel du backend doit correspondre au projet et au commit demandés.

Un service ADB persistant utilise le propriétaire non privilégié du SDK et sa clé
ADB existante. Les clients MCP restent sur le socket local standard ; aucune clé
n’est remplacée et aucune application de tablette n’est installée par la migration.

### Installation Android sur une tablette USB du serveur central

Sur `devmcp-admin`, `android.devices` liste les numéros ADB. L’action asynchrone
`android.install` reçoit `project_id`, `build_id` (job `android.build` local réussi)
et `device` (numéro exact autorisé). Elle vérifie le projet, le SHA-256 et la
signature de l’APK debug publié, puis installe avec `adb install -r` sans
désinstaller ni autoriser un downgrade. Elle lance l’application et expose
`screenshot.png` via `artifact_list` / `artifact_get` du job d’installation.
La capture est propre à chaque job. Aucun chemin APK ou téléchargement arbitraire
n’est accepté. Cette action concerne les builds locaux du serveur central.
Un lancement confirmé ne prouve pas que les appels réseau de l’application
fonctionnent : vérifier la capture et le backend séparément.

### Un seul essai conservé par projet et plateforme

Au démarrage d’un **nouveau job** iOS ou Android, le runner prend le verrou
de build puis supprime tous les dossiers des essais précédents de cette plateforme,
réussis ou échoués : logs complets, DerivedData, sources Cordova préparées,
archives Xcode, exports IPA/APK et cache SwiftPM propre au projet. Les sources
versionnées et le backend restent indépendants des dossiers de build.

L’essai courant reste sur disque, même en échec, jusqu’au rebuild suivant.
Une reprise du même job réussi réutilise son résultat ; elle ne nettoie rien.
Un job concurrent ne peut pas déclencher le nettoyage d’un build en cours.
Les liens de la plateforme sont retirés de l’index, et les anciens paquets
publiés et téléversements incomplets sont supprimés du serveur central dès le
début du build authentifié. **Les anciens liens deviennent invalides, même si
le nouveau build échoue.** iOS et Android, les projets et les machines sont isolés.
L’historique des états de jobs et ses extraits de diagnostic bornés reste dans
le registre ; les gros fichiers et journaux complets ne s’accumulent plus.

## Discover signing teams instead of guessing identifiers

1. `action_list({"project":"my-app"})` returns public IDs such as `ios.capabilities` and `ios.build`. `ios_build` is an internal job operation, not a public action ID.
2. `action_start({"project":"my-app","action":"ios.capabilities"})` queues a read-only inspection. Await its `job_status` result.
3. The result adds `signing_teams`, e.g. `[{"id":"FB3A74YU84","name":"Listee","signing_certificate_count":2}]`, and an observation timestamp. Actual values come from the target Mac, never a hardcoded team list. Public certificates are matched to valid codesigning identities with available private keys. The Team ID is certificate subject **OU**, the label is **O**; the identifier in the common name **CN** is not used. Expired certificates, missing private signing identities and duplicate certificates do not become extra teams. This inventory is not a guarantee of provisioning or export authorization.
4. `action_describe({"project":"my-app","action":"ios.build"})` supplies `arguments_schema`, guidance and the latest inventory for this machine. Fresh observations (15 minutes, measured from central receipt) provide named choices and a JSON Schema `enum`. Missing/old observations are explicitly `refresh_required`/`stale`, never silently current. Refresh with step 2.
5. Start `ios.build` with explicit `target` and exact 40-character `commit`. For a device, choose `team_id` from the discovered IDs, or explicitly set it in the project's existing `.devmcp/ios.json`. Even a single team is never selected implicitly. Simulator builds accept neither signing team nor export method.

Unknown actions and invalid build arguments return an MCP tool result with `isError: true`, a JSON error code, explanation and relevant choices/next action. They do not become a generic internal JSON-RPC error. An unknown team in a fresh central observation is refused before source packaging/queueing. The Mac always rechecks the chosen or configured team against its live keychain **before build retention and Xcode execution**, regardless of the central observation's age. Invalid signing choices do not delete the preceding build.

No new SQL table, arbitrary commands, private key export or account credential storage is introduced. The existing `signing_identities` field is retained for compatibility, but clients should use `signing_teams` for selection. Existing explicit project `team_id` settings are preserved.

## Exact commits on feature branches

For managed `ios.build` and `android.build`, the exact commit may belong to any existing branch of the registered repository. The central fetches and prunes that repository's branch refs before checking reachability; tag-only, unknown and no-longer-reachable commits are refused. The repository allowlist, exact SHA, file/path validation and snapshot limits remain enforced. No branch is merged or selected implicitly. Hosting create/sync/deploy retain their existing default-branch policy.

Source capture happens before queue insertion. A refusal returns an MCP tool error with a fixed `SOURCE_*` code and `job_created: false`, rather than an internal transport error. Git stderr, local paths and credentials are never included. `ios.capabilities` does not capture source, which explains why it can succeed while source preparation fails for a build. Known failures are logged by code, project and operation only. A successful build submission returns the existing persistent `job_id`; its status must still be checked through completion and artifact availability.

## Progression et distribution protégée

Chaque changement d’étape et chaque point de progression durable transmettent
un seul message à \`/v1/agent/job-result\`. Ce message renouvelle le bail et tient
à jour la présence de la machine. Les pings d’annonce de l’agent restent distincts.
Une réponse transitoire 429, 502, 503 ou 504 sur la progression déclenche au
maximum deux nouvelles tentatives après 2 et 4 secondes. Aucun redémarrage de
commande ni nouvel export n’est déclenché. Un rejet du bail reste bloquant.

Le PIN du portail est indépendant de `ios.build`. Appeler `action_list` sur
`devmcp` pour découvrir les projets dès la réception d’une IPA signée
pour appareil, même avant la création de `access.json`. Utiliser `action_run` sur ce
même projet avec `distribution.<projet>.status` pour vérifier l’état.
Avant la première activation, `enabled=false` et `versions=[]` sont normaux.
Utiliser `enable` pour autoriser la publication au prochain cycle de synchronisation.
Si la distribution est active,
`rotate` remplace le PIN et révoque les sessions et liens existants.
`disable` suspend la distribution.

Pour \`enable\` et \`rotate\`, le champ facultatif \`arguments.pin\` est une chaîne
de six chiffres ASCII, zéro initial compris. Vérifier \`ok=true\`,
\`result.enabled=true\` et \`result.pin_source="provided"\`. Le code choisi
n’est pas renvoyé. Sans ce champ, \`result.pin_source="generated"\` indique
un PIN aléatoire affiché une seule fois dans \`result.pin\`. Ne pas transmettre
le PIN dans un job ni dans les journaux.
