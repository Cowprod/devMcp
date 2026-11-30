# Brief devMCP · Connexion et télémétrie des appareils

## Objectif

Développer une application Android ou iOS qui relève l’état d’une tablette et l’envoie à sa fiche existante dans Lab Monitor. Elle doit continuer à collecter sans réseau, reprendre les envois après reconnexion et afficher l’heure du dernier envoi accepté.

**Lot 1, utilisable avec le serveur actuel** — IP de la tablette, inventaire Android, batterie, charge, température de la batterie, écran, RAM, stockage interne, état Wi-Fi et uptime.

**Lot 2** — Temps CPU de l’application dans la télémétrie et dernière position GPS dans l’administration, si le partage est activé.

## Flux de bout en bout

```mermaid
sequenceDiagram
    participant A as Administrateur devMCP
    participant T as Tablette
    participant S as TouchDeck
    T->>S: POST enrollment action=request
    S-->>T: 202 pending, code de rapprochement
    A->>S: Dashboard Appareils · vérifier le code et approuver
    T->>S: POST enrollment action=poll
    S-->>T: 200 approved, identifiant et jeton de télémétrie
    T->>T: Relève les mesures, horodate et met en file
    T->>S: POST du lot et de l’inventaire au premier envoi
    S-->>T: 200 avec le nombre de relevés acceptés
    T->>T: Retire du stockage local les relevés du lot accepté
    Note over T,S: Si le réseau tombe, conserver le lot et ses horodatages
    T->>S: Renvoie le lot après reconnexion
    S-->>T: 200, les mesures identiques sont dédupliquées
```

## 1. Connexion automatique avec approbation

Préremplir l’URL privée de TouchDeck dans la configuration de l’app du Lab. Le réseau ZeroTier doit être joignable et l’app doit valider TLS avec l’AC du Lab. Garder le réglage de l’URL modifiable si nécessaire.

Au premier lancement, l’app génère et conserve un identifiant aléatoire de **32 caractères hexadécimaux minuscules** et une preuve aléatoire de **64 caractères hexadécimaux minuscules**. Ces deux valeurs sont produites par un générateur cryptographique. Conserver la preuve et, après approbation, le jeton dans le stockage sécurisé de la plateforme. [Android Keystore](https://developer.android.com/privacy-and-security/keystore)

```http
POST /v1/device/lab-monitor/enrollment HTTP/1.1
Content-Type: application/json
X-DevMCP-Device: <identifiant-aléatoire>
Authorization: Bearer <preuve-aléatoire>
```

```json
{
  "protocol_version": 1,
  "action": "request",
  "label": "iPhone de test",
  "platform": "ios",
  "model": "iPhone"
}
```

`platform` vaut `ios` ou `android`. `label` est obligatoire et `model` facultatif. TouchDeck répond `202` avec `{"protocol_version":1,"ok":true,"status":"pending","code":"A1B2C3","poll_after_seconds":5}`. Afficher **En attente d’approbation** et le code retourné. Le code affiché sert au rapprochement visuel côté Dashboard.

Dans **Lab Monitor → Appareils**, ouvrir la demande, comparer le code, choisir la fiche de l’appareil et cliquer **Approuver**. Une demande expire après 30 minutes. Le bouton de paramétrage de la liste permet de créer une fiche si nécessaire.

L’app interroge ensuite la même URL avec les mêmes en-têtes. Respecter `poll_after_seconds` et ne lancer qu’un poll à la fois.

```json
{"protocol_version":1,"action":"poll"}
```

- `202 pending` laisse l’app en attente.
- `200 approved` renvoie `device_id` et `token` en plus de `protocol_version`, `ok` et `status`. Enregistrer ces deux valeurs avant de démarrer les envois. Un poll répété avec la même preuve récupère les mêmes identifiants pendant 24 heures après approbation.
- `200 denied`, `expired` ou `revoked` arrête l’attente et propose de refaire une demande avec un nouvel identifiant et une nouvelle preuve. En cas de coupure réseau pendant l’attente, reprendre avec les valeurs déjà stockées.

## 2. Envoi des mesures après approbation

```http
POST /v1/device/lab-monitor HTTP/1.1
Content-Type: application/json
X-DevMCP-Device: <device_id-renvoyé>
Authorization: Bearer <token-renvoyé>
```

L’identité de la tablette vient de ce rattachement. Une adresse IP peut changer à n’importe quel moment. Le corps JSON ne contient ni identifiant SQL, ni IMEI, ni numéro de série, ni SSID. Le fabricant relevé enrichit les observations. La marque du référentiel reste administrable séparément.

## Lot 1 · Exemples acceptés par l’API déployée

### Premier contact ou changement de réseau

Envoyer les mesures avec un inventaire au premier contact. Après un changement de réseau ou une mise à jour de l’app, renvoyer un instantané complet de l’inventaire. Il est daté avec le relevé le plus récent du lot. Les adresses décrivent les interfaces réellement visibles sur la tablette, y compris celle du VPN si Android la remonte. Pour IPv6, retirer le suffixe d’interface éventuel, par exemple `%wlan0`, du champ `address`. [Android LinkProperties](https://developer.android.com/reference/android/net/LinkProperties)

Les horodatages et valeurs ci-dessous sont des exemples. Générer `at` à partir de l’heure réelle du relevé.

```json
{
  "protocol_version": 1,
  "samples": [
    {
      "at": "2026-11-29T08:30:00Z",
      "values": {
        "battery_percent": 78,
        "battery_temperature_celsius": 32.4,
        "charging": 1,
        "screen_on": 1,
        "memory_total": 4294967296,
        "memory_used": 2952790016,
        "disk_total": 68719476736,
        "disk_free": 22548578304,
        "wifi_rssi_dbm": -58,
        "wifi_link_mbps": 144,
        "uptime": 18623
      }
    }
  ],
  "inventory": {
    "manufacturer": "Fabricant",
    "model": "Tablette de test",
    "os": "Android 15",
    "android_api": 35,
    "architecture": "arm64-v8a",
    "app_version": "1.0.0",
    "network_transport": "wifi",
    "addresses": [
      { "interface": "wlan0", "address": "192.0.2.24", "prefix": 24 },
      { "interface": "wlan0", "address": "2001:db8:42::24", "prefix": 64 }
    ]
  }
}
```

| Mesure | Champs | Unité et sens |
| --- | --- | --- |
| Batterie | `battery_percent`, `battery_temperature_celsius`, `charging` | %, °C de la batterie et état de charge effective, entier `0` ou `1`. Normaliser la température en °C avant l’envoi. [BatteryManager](https://developer.android.com/reference/android/os/BatteryManager) |
| Écran | `screen_on` | Entier `0` ou `1` pour l’état interactif de l’appareil. |
| RAM | `memory_total`, `memory_used` | Octets. Pour une estimation système, utiliser `totalMem` et `totalMem - availMem`. [ActivityManager.MemoryInfo](https://developer.android.com/reference/android/app/ActivityManager.MemoryInfo) |
| Stockage | `disk_total`, `disk_free` | Octets du volume interne où l’app écrit. Utiliser l’espace disponible pour l’application. [StatFs](https://developer.android.com/reference/android/os/StatFs) |
| Wi-Fi | `wifi_rssi_dbm`, `wifi_link_mbps` | Signal en dBm et vitesse de liaison en Mbit/s. Le débit réel de transfert n’est pas mesuré par ces champs. |
| Uptime | `uptime` | Secondes depuis le démarrage de la tablette. |
| Adresses | `inventory.addresses[]` | Nom d’interface, adresse IPv4 ou IPv6 et longueur du préfixe. Jusqu’à 32 adresses. |

`inventory.network_transport` accepte `wifi`, `ethernet`, `cellular`, `vpn`, `none` ou `other`. Tous les champs de mesure sont facultatifs. Omettre les valeurs indisponibles et réserver `0` aux mesures dont la valeur est réellement zéro.

### Envoi régulier et reprise hors ligne

Regrouper les relevés en attente après reconnexion. Conserver leur heure d’origine. La réponse à l’exemple suivant confirme deux relevés, y compris le heartbeat vide.

```json
{
  "protocol_version": 1,
  "samples": [
    {
      "at": "2026-11-29T08:31:00Z",
      "collection_trigger": "foreground",
      "values": { "battery_percent": 78, "charging": 1 }
    },
    {
      "at": "2026-11-29T08:32:00Z",
      "values": {}
    }
  ]
}
```

```http
HTTP/1.1 200 OK
Content-Type: application/json

{"protocol_version":1,"ok":true,"accepted":2}
```

- `collection_trigger` est facultatif et se place dans le relevé, au même niveau que `at` et `values`. Valeurs acceptées, issues du diagnostic d’iOS 0.4.7 : `foreground`, `background_transition`, `location_event` et `bg_refresh`. L’omettre quand le déclencheur est inconnu. `location_event` décrit la raison de la collecte et ne contient aucune coordonnée GPS.
- Le serveur conserve les déclencheurs individuels pendant 24 h. S’il reçoit plusieurs fois le même relevé, il garde le premier déclencheur renseigné. La fiche du tableau de bord affiche celui du dernier relevé lorsqu’il est renseigné. L’historique affiche chaque relevé annoté dans la période sélectionnée.
- De 1 à 60 relevés par lot et 32 Kio au maximum. Horodatage UTC à la seconde, âgé de moins de 24 h et avec une marge de 15 s dans le futur. Écarter les entrées expirées avant de réessayer.
- Après perte de réseau, `429` ou `503`, réessayer avec temporisation progressive et les mêmes horodatages. Le serveur déduplique par équipement, métrique et horodatage. `accepted` compte les relevés validés du lot.
- Sur `401`, signaler un problème de provisionnement. Sur `400`, vérifier les noms des champs, les unités et l’heure. Sur `413`, réduire le lot. Sur `415`, envoyer `application/json`.
- Pour la première version, viser un relevé par minute quand l’app est ouverte. En arrière-plan, utiliser WorkManager avec une connexion disponible. Son intervalle périodique minimal est de 15 minutes et Android peut retarder l’exécution. [PeriodicWorkRequest](https://developer.android.com/reference/androidx/work/PeriodicWorkRequest)

## Lot 2 · CPU de l’application et position GPS

### CPU

Mesurer au minimum le **temps CPU du processus de l’app**. Calculer le delta de `Process.getElapsedCpuTime()` entre deux relevés, et le rapprocher du temps écoulé monotone sur le même intervalle. Reprendre un nouveau point de départ au redémarrage de l’app. Prévoir un champ séparé pour le CPU global de la tablette si une source système le fournit réellement. Une température CPU nécessite également une mesure dédiée. [Android Process](https://developer.android.com/reference/android/os/Process)

Envoyer les deux compteurs entiers (delta ≥ 0, intervalle > 0) dans le même objet `values` de `POST /v1/device/lab-monitor`. L’administration peut afficher le rapport en pourcentage d’un cœur. Un processus multicœur peut dépasser 100 %.

```json
{
  "app_cpu_time_ms_delta": 340,
  "app_cpu_interval_ms": 60000
}
```

### GPS et localisation

Ajouter une option de partage **désactivée par défaut**. Au lancement du pilote, demander l’autorisation au moment où l’utilisateur active la localisation et relever la position pendant l’utilisation. Android peut accorder une position approximative. L’app garde la télémétrie normale quand l’utilisateur refuse ou désactive la permission. [Permissions Android](https://developer.android.com/training/permissions/requesting) · [Localisation approximative](https://developer.android.com/codelabs/approximate-location)

Envoyer en HTTPS par `POST /v1/device/lab-monitor/location` avec les mêmes en-têtes `X-DevMCP-Device`, `Authorization` et `Content-Type` que la télémétrie. Les coordonnées WGS84 et l’horodatage UTC du relevé sont requis. `accuracy_m` et `provider` sont facultatifs. Appliquer la même fenêtre temporelle que pour la télémétrie et limiter le corps à 2 Kio.

```json
{
  "protocol_version": 1,
  "position": {
    "at": "2026-11-29T08:30:02Z",
    "latitude": 48.85,
    "longitude": 2.35,
    "accuracy_m": 25,
    "provider": "fused"
  }
}
```

TouchDeck renvoie `HTTP 200` avec `{"protocol_version":1,"ok":true}` pour un relevé GPS valide. Si l’app réessaie une position déjà connue ou plus ancienne, elle reçoit le même accusé de réception et la dernière position reste inchangée. L’API renvoie `401` si les identifiants sont invalides et `400` si le relevé est invalide.

La dernière position est visible dans **Inventaire → Équipements → Modifier la fiche** après connexion administrateur. La carte du Lab signale par un repère vert une position datant de moins de 15 minutes. Seul ce booléen transite dans la carte du Lab et son SSE. Le clic ouvre la carte GPS authentifiée, avec un fond OpenStreetMap et un marqueur calculé localement. Les coordonnées sont exclues de la télémétrie générale et de son historique. La position a son propre horodatage. **Dernière télémétrie reçue** sur la carte indique la réception du dernier lot de mesures, avec ou sans GPS.

## Validation attendue pour le pilote

1. Ouvrir l’app sans identifiants saisis, approuver l’appareil dans le Dashboard et vérifier que ses mesures arrivent sur sa fiche, avec IP, batterie, température batterie, RAM et espace libre lorsque disponibles.
2. Couper le réseau, produire deux relevés, le rétablir et vérifier le rattrapage sans doublons.
3. Changer de réseau et vérifier la mise à jour des adresses sans créer de fiche supplémentaire.
4. Tester un jeton invalide, une mesure manquante et un heartbeat vide.
5. Pour le lot 2, vérifier que le refus de localisation ne bloque aucun autre envoi et que les coordonnées ne sont visibles qu’avec une session d’administration.
