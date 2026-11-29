-- Initial catalogues. Run on the business database, under migration lock.
START TRANSACTION;
INSERT INTO T_EQUIPMENTTYPE (EQT_CH_NAME,EQT_DT_CREATION,EQT_CH_CREATION,EQT_N_ORDER)
SELECT catalogue.nom,UTC_TIMESTAMP(6),'service:lab-monitor-migration',catalogue.ordre FROM (
SELECT 'Serveur' AS nom,10 AS ordre UNION ALL SELECT 'Machine virtuelle',20 UNION ALL SELECT 'NAS',30 UNION ALL SELECT 'Imprimante',40 UNION ALL SELECT 'Tablette',50 UNION ALL SELECT 'Téléphone',60 UNION ALL SELECT 'Ordinateur',70 UNION ALL SELECT 'Switch',80 UNION ALL SELECT 'Routeur',90 UNION ALL SELECT 'Prise',100 UNION ALL SELECT 'Onduleur',110 UNION ALL SELECT 'Périphérique',120 UNION ALL SELECT 'Fabrication',130 UNION ALL SELECT 'Conteneur',140
) AS catalogue WHERE NOT EXISTS (SELECT 1 FROM T_EQUIPMENTTYPE WHERE EQT_CH_NAME=catalogue.nom AND EQT_N_MID IS NULL);
INSERT INTO T_RELATIONTYPE (RET_CH_NAME,RET_CH_INVERSE,RET_DT_CREATION,RET_CH_CREATION,RET_N_ORDER)
SELECT catalogue.nom,catalogue.inverse,UTC_TIMESTAMP(6),'service:lab-monitor-migration',catalogue.ordre FROM (
SELECT 'Héberge' AS nom,'Hébergé par' AS inverse,10 AS ordre UNION ALL SELECT 'Connecté en USB','Connecté en USB à',20 UNION ALL SELECT 'Alimente','Alimenté par',30 UNION ALL SELECT 'Connecté au réseau','Connecté au réseau à',40 UNION ALL SELECT 'Utilise le stockage','Fournit le stockage à',50
) AS catalogue WHERE NOT EXISTS (SELECT 1 FROM T_RELATIONTYPE WHERE RET_CH_NAME=catalogue.nom AND RET_N_MID IS NULL);
INSERT INTO T_LINKTYPE (LKT_CH_NAME,LKT_DT_CREATION,LKT_CH_CREATION,LKT_N_ORDER)
SELECT catalogue.nom,UTC_TIMESTAMP(6),'service:lab-monitor-migration',catalogue.ordre FROM (
SELECT 'Administration' AS nom,10 AS ordre UNION ALL SELECT 'Application',20 UNION ALL SELECT 'Supervision',30 UNION ALL SELECT 'API',40 UNION ALL SELECT 'Documentation',50 UNION ALL SELECT 'Dépôt source',60 UNION ALL SELECT 'Connexion distante',70 UNION ALL SELECT 'Stockage',80
) AS catalogue WHERE NOT EXISTS (SELECT 1 FROM T_LINKTYPE WHERE LKT_CH_NAME=catalogue.nom AND LKT_N_MID IS NULL);
INSERT INTO T_RETENTIONPOLICY (RTP_N_RESOLUTION,RTP_N_DURATION,RTP_DT_CREATION,RTP_CH_CREATION,RTP_N_ORDER)
SELECT catalogue.resolution,catalogue.duree,UTC_TIMESTAMP(6),'service:lab-monitor-migration',catalogue.ordre FROM (
SELECT 10 AS resolution,86400 AS duree,10 AS ordre UNION ALL SELECT 60,2592000,20 UNION ALL SELECT 900,31536000,30 UNION ALL SELECT 3600,NULL,40
) AS catalogue WHERE NOT EXISTS (SELECT 1 FROM T_RETENTIONPOLICY WHERE RTP_N_EQU_ID IS NULL AND RTP_N_MTT_ID IS NULL AND RTP_N_RESOLUTION=catalogue.resolution AND RTP_N_MID IS NULL);
INSERT INTO T_METRICTYPE (MTT_CH_KEY,MTT_CH_NAME,MTT_CH_UNIT,MTT_DT_CREATION,MTT_CH_CREATION,MTT_N_ORDER)
VALUES
 ('cpu_percent','CPU','%',UTC_TIMESTAMP(6),'service:lab-monitor-migration',10),
 ('load_1','Charge à une minute',NULL,UTC_TIMESTAMP(6),'service:lab-monitor-migration',20),
 ('memory_total','RAM totale','o',UTC_TIMESTAMP(6),'service:lab-monitor-migration',30),
 ('memory_used','RAM utilisée','o',UTC_TIMESTAMP(6),'service:lab-monitor-migration',40),
 ('uptime','Temps de fonctionnement','s',UTC_TIMESTAMP(6),'service:lab-monitor-migration',50),
 ('disk_total','Capacité du système de fichiers racine','o',UTC_TIMESTAMP(6),'service:lab-monitor-migration',60),
 ('disk_free','Espace disponible sur la racine','o',UTC_TIMESTAMP(6),'service:lab-monitor-migration',70)
ON DUPLICATE KEY UPDATE MTT_CH_KEY=MTT_CH_KEY;
INSERT INTO T_METRICTYPE (MTT_CH_KEY,MTT_CH_NAME,MTT_CH_UNIT,MTT_DT_CREATION,MTT_CH_CREATION,MTT_N_ORDER)
VALUES ('telemetry_http_body_bytes','Corps HTTP de collecte reçu','o',UTC_TIMESTAMP(6),'service:lab-monitor-migration',80)
ON DUPLICATE KEY UPDATE MTT_CH_KEY=MTT_CH_KEY;
INSERT INTO T_METRICTYPE (MTT_CH_KEY,MTT_CH_NAME,MTT_CH_UNIT,MTT_DT_CREATION,MTT_CH_CREATION,MTT_N_ORDER)
VALUES ('network_rx_bytes_second','Débit entrant mesuré','o/s',UTC_TIMESTAMP(6),'service:lab-monitor-migration',90),
       ('network_tx_bytes_second','Débit sortant mesuré','o/s',UTC_TIMESTAMP(6),'service:lab-monitor-migration',100),
       ('gpu_percent','Activité GPU','%',UTC_TIMESTAMP(6),'service:lab-monitor-migration',110),
       ('temp_celsius','Température maximale relevée','°C',UTC_TIMESTAMP(6),'service:lab-monitor-migration',120),
       ('battery_percent','Batterie','%',UTC_TIMESTAMP(6),'service:lab-monitor-migration',130),
       ('battery_temperature_celsius','Température de la batterie','°C',UTC_TIMESTAMP(6),'service:lab-monitor-migration',140),
       ('charging','Charge effective','bool',UTC_TIMESTAMP(6),'service:lab-monitor-migration',150),
       ('screen_on','Écran interactif','bool',UTC_TIMESTAMP(6),'service:lab-monitor-migration',160),
       ('wifi_rssi_dbm','Signal Wi-Fi','dBm',UTC_TIMESTAMP(6),'service:lab-monitor-migration',170),
       ('wifi_link_mbps','Vitesse de liaison Wi-Fi','Mbit/s',UTC_TIMESTAMP(6),'service:lab-monitor-migration',180),
       ('app_cpu_time_ms_delta','Temps CPU de l’application','ms',UTC_TIMESTAMP(6),'service:lab-monitor-migration',190),
       ('app_cpu_interval_ms','Intervalle de mesure CPU de l’application','ms',UTC_TIMESTAMP(6),'service:lab-monitor-migration',200)
ON DUPLICATE KEY UPDATE MTT_CH_KEY=MTT_CH_KEY;
COMMIT;
