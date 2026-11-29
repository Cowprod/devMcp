# Télémétrie Android vers Lab Monitor

## Raccordement

- POST HTTPS sur `/v1/device/lab-monitor` depuis le réseau privé du Lab.
- `Content-Type: application/json`, `X-DevMCP-Device: <identifiant d’installation>` (32 chiffres hexadécimaux minuscules), `Authorization: Bearer <jeton>` (64 chiffres hexadécimaux minuscules).
- Le serveur associe ces identifiants à une fiche équipement existante dans sa configuration privée. Une fiche machine agent ou locale ne peut pas recevoir de mesures par cette API.
- Provisionner un jeton aléatoire par installation. Stocker son empreinte SHA-256 côté serveur et le jeton sur la tablette, chiffré par une clé du système Android. Utiliser la chaîne de confiance TLS configurée pour le Lab.
- Les propriétés constructeur et modèle remontées sont des observations. Les attributs administrés de la fiche, dont la marque du référentiel, restent sous le contrôle de l’administration.

## Corps version 1

```json
{
  "protocol_version": 1,
  "samples": [
    {
      "at": "2026-11-29T08:00:00Z",
      "values": {
        "battery_percent": 78,
        "battery_temperature_celsius": 32.4,
        "charging": 1,
        "screen_on": 1,
        "wifi_rssi_dbm": -58,
        "wifi_link_mbps": 144
      }
    }
  ],
  "inventory": {
    "manufacturer": "Fabricant",
    "model": "Tablette",
    "os": "Android 15",
    "android_api": 35,
    "architecture": "arm64-v8a",
    "app_version": "1.0.0",
    "network_transport": "wifi"
  }
}
```

Générer un horodatage UTC à la seconde pour chaque relevé. Envoyer au maximum 60 échantillons et 32 Kio par requête. L’horodatage doit dater de moins de 24 h et ne pas dépasser l’heure du serveur de plus de 15 secondes.

- Batterie en pourcents et température de batterie en degrés Celsius. Convertir la valeur Android si l’API la fournit en dixièmes de degré.
- `charging` et `screen_on` valent les entiers `0` ou `1`.
- `wifi_rssi_dbm` est en dBm et `wifi_link_mbps` en Mbit/s de liaison.
- Champs facultatifs `memory_total`, `memory_used`, `disk_total` et `disk_free` en octets. Le stockage correspond au volume interne de l’application. `uptime` est en secondes.
- L’inventaire est facultatif. Envoyer à l’inscription et lors d’un changement. `network_transport` accepte `wifi`, `ethernet`, `cellular`, `vpn`, `none` ou `other`. Si des adresses sont nécessaires, `addresses` contient des objets `interface`, `address` et `prefix`.
- Omettre les mesures inaccessibles. Un objet `values` vide sert de heartbeat. L’API ne demande ni numéro de série, ni IMEI, ni SSID.

## Réponse et reprise

`200 {"protocol_version":1,"ok":true,"accepted":1}` confirme la réception du lot. Les doublons d’une mesure pour le même équipement, la même métrique et le même horodatage sont dédupliqués. `accepted` compte les échantillons validés dans le lot.

Garder une file locale bornée et réessayer avec les mêmes horodatages après un échec réseau, un `429` ou un `503`. Un `401` demande de corriger le provisionnement. Un `400` indique un lot invalide. Un `413` demande un lot plus petit. Utiliser `application/json` si le serveur répond `415`.

Collecter plus fréquemment lorsque l’application est active. Android fixe le minimum de travail périodique de WorkManager à 15 minutes, avec une exécution soumise aux contraintes du système. [PeriodicWorkRequest](https://developer.android.com/reference/androidx/work/PeriodicWorkRequest)
