# Brief devMCP · Application de télémétrie pour tablettes Android

## Objectif

Développer une application Android qui relève l’état d’une tablette et l’envoie à sa fiche existante dans Lab Monitor. Elle doit continuer à collecter sans réseau, reprendre les envois après reconnexion et afficher l’heure du dernier envoi accepté.

**Lot 1, utilisable avec le serveur actuel** — IP de la tablette, inventaire Android, batterie, charge, température de la batterie, écran, RAM, stockage interne, état Wi-Fi et uptime.

**Lot 2, extension du serveur à développer** — CPU et GPS. Les exemples dédiés décrivent le flux attendu pour cette extension. Le point d’entrée actuel refuse les champs supplémentaires avec un HTTP 400.

## Flux de bout en bout

```mermaid
sequenceDiagram
    participant A as Administrateur devMCP
    participant T as Tablette
    participant S as TouchDeck
    A->>S: Associe une installation à une fiche équipement existante
    A->>T: Fournit URL, CA et identifiants de cette installation
    T->>T: Relève les mesures, horodate et met en file
    T->>S: POST du lot et de l’inventaire au premier envoi
    S-->>T: 200 avec le nombre de relevés acceptés
    T->>T: Retire du stockage local les relevés du lot accepté
    Note over T,S: Si le réseau tombe, conserver le lot et ses horodatages
    T->>S: Renvoie le lot après reconnexion
    S-->>T: 200, les mesures identiques sont dédupliquées
```

## Raccordement et en-têtes

Renseigner l’URL HTTPS de TouchDeck joignable via ZeroTier et configurer la confiance TLS avec l’AC du Lab. Un administrateur associe une installation à une tablette déjà présente dans l’inventaire. L’application reçoit un identifiant aléatoire de 32 caractères hexadécimaux minuscules et un jeton distinct de 64 caractères hexadécimaux minuscules. Conserver le jeton chiffré avec une clé Android Keystore. [Configuration TLS Android](https://developer.android.com/privacy-and-security/security-config) · [Android Keystore](https://developer.android.com/privacy-and-security/keystore)

```http
POST /v1/device/lab-monitor HTTP/1.1
Content-Type: application/json
X-DevMCP-Device: <identifiant-installation>
Authorization: Bearer <jeton-installation>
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

- De 1 à 60 relevés par lot et 32 Kio au maximum. Horodatage UTC à la seconde, âgé de moins de 24 h et avec une marge de 15 s dans le futur. Écarter les entrées expirées avant de réessayer.
- Après perte de réseau, `429` ou `503`, réessayer avec temporisation progressive et les mêmes horodatages. Le serveur déduplique par équipement, métrique et horodatage. `accepted` compte les relevés validés du lot.
- Sur `401`, signaler un problème de provisionnement. Sur `400`, vérifier les noms des champs, les unités et l’heure. Sur `413`, réduire le lot. Sur `415`, envoyer `application/json`.
- Pour la première version, viser un relevé par minute quand l’app est ouverte. En arrière-plan, utiliser WorkManager avec une connexion disponible. Son intervalle périodique minimal est de 15 minutes et Android peut retarder l’exécution. [PeriodicWorkRequest](https://developer.android.com/reference/androidx/work/PeriodicWorkRequest)

## Lot 2 · Flux CPU et GPS à implémenter côté serveur

Ces exemples fixent la cible de développement. Le client v1 doit continuer à envoyer les autres mesures sur le point d’entrée actuel jusqu’à validation de l’extension.

### CPU

Mesurer au minimum le **temps CPU du processus de l’app**. Calculer le delta de `Process.getElapsedCpuTime()` entre deux relevés, et le rapprocher du temps écoulé monotone sur le même intervalle. Reprendre un nouveau point de départ au redémarrage de l’app. Prévoir un champ séparé pour le CPU global de la tablette si une source système le fournit réellement. Une température CPU nécessite également une mesure dédiée. [Android Process](https://developer.android.com/reference/android/os/Process)

Exemple du fragment `values` proposé pour une future version du flux :

```json
{
  "app_cpu_time_ms_delta": 340,
  "app_cpu_interval_ms": 60000
}
```

### GPS et localisation

Ajouter une option de partage **désactivée par défaut**. Au lancement du pilote, demander l’autorisation au moment où l’utilisateur active la localisation et relever la position pendant l’utilisation. Android peut accorder une position approximative. L’app garde la télémétrie normale quand l’utilisateur refuse ou désactive la permission. [Permissions Android](https://developer.android.com/training/permissions/requesting) · [Localisation approximative](https://developer.android.com/codelabs/approximate-location)

Proposition de flux privé sur `POST /v1/device/lab-monitor/location` avec les mêmes identifiants d’installation. Conserver l’heure de la mesure, les coordonnées WGS84 et la précision en mètres quand elle est connue. Côté serveur, limiter la V1 de ce flux à la dernière position, derrière la session d’administration. Le flux SSE de la carte consultable via ZeroTier ne publie aucune coordonnée GPS.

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

## Validation attendue pour le pilote

1. Enrôler une tablette déjà dans l’inventaire et vérifier que ses mesures arrivent sur sa fiche, avec IP, batterie, température batterie, RAM et espace libre lorsque disponibles.
2. Couper le réseau, produire deux relevés, le rétablir et vérifier le rattrapage sans doublons.
3. Changer de réseau et vérifier la mise à jour des adresses sans créer de fiche supplémentaire.
4. Tester un jeton invalide, une mesure manquante et un heartbeat vide.
5. Pour le lot 2, vérifier que le refus de localisation ne bloque aucun autre envoi et que les coordonnées ne sont visibles qu’avec une session d’administration.
