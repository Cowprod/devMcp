<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use Cowprod\DevMcp\Project\CowprodPhpSocle;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class Inventory
{
    public const SELECTORS=['plan','equipment','site','zone','equipmentType','relationType','linkType','service','brand'];

    public const TABLES = [
        'site' => ['T_SITE', 'SIT', 'Sites', [
            'CH_NAME'=>['Nom', 'required'], 'CH_ADDRESS'=>['Adresse','text'], 'CH_DESCRIPTION'=>['Description','long'],
        ]],
        'zone' => ['T_ZONE', 'ZON', 'Zones', [
            'CH_NAME'=>['Nom','required'], 'N_SIT_ID'=>['Site','site',true], 'N_ZON_ID'=>['Zone parente','zone'],
        ]],
        'brand' => ['T_BRAND','BRD','Marques', [
            'CH_NAME'=>['Nom','required'],
        ]],
        'equipment' => ['T_EQUIPMENT', 'EQU', 'Équipements', [
            'CH_NAME'=>['Nom','required'], 'N_EQT_ID'=>['Type','equipmentType'], 'N_SIT_ID'=>['Site','site'],
            'N_ZON_ID'=>['Zone ou sous-zone','zone'], 'CH_DISPOSITION'=>['Situation','disposition'],
            'N_BRD_ID'=>['Marque','brand'], 'CH_MODEL'=>['Modèle','text'], 'CH_SERIAL'=>['Numéro de série','text'],
            'CH_OWNER'=>['Propriétaire','text'], 'CH_USER'=>['Utilisateur','text'], 'CH_DESCRIPTION'=>['Description','long'],
        ]],
        'interface' => ['T_INTERFACE', 'INT', 'Interfaces réseau', [
            'N_EQU_ID'=>['Équipement','equipment',true], 'CH_NAME'=>['Interface du NAS ou de l’équipement','required'],
            'CH_MAC'=>['Adresse MAC','macAddress'],
            'CH_COUNTERSOURCE'=>['Source prévue du débit','counterSource'],
            'N_EQU_SWITCH_ID'=>['Switch ou routeur','equipment'], 'CH_SWITCHPORT'=>['Port du switch','switchPort'],
        ]],
        'service' => ['T_SERVICE', 'SER', 'Services', [
            'CH_NAME'=>['Nom','required'], 'N_EQU_ID'=>['Équipement','equipment',true], 'CH_PROTOCOL'=>['Protocole','short'],
            'N_PORT'=>['Port','port'],
        ]],
        'check' => ['T_CHECK', 'CHK', 'Tests', [
            'N_EQU_ID'=>['Équipement','equipment',true], 'CH_NAME'=>['Nom','required'], 'CH_KIND'=>['Test','checkKind'],
            'CH_TARGET'=>['Adresse IP, nom ou URL','required'], 'N_PORT'=>['Port (test de port)','port'],
            'CH_INTERVAL'=>['Fréquence','checkInterval'], 'CH_STATUS'=>['Code HTTP attendu (URL)','short'],
            'CH_CONTENT'=>['Texte attendu (URL)','text'], 'CH_TLS'=>['Certificat (URL)','checkTls'],
        ]],
        'link' => ['T_LINK', 'LNK', 'Liens', [
            'CH_NAME'=>['Nom','required'], 'N_LKT_ID'=>['Type de lien','linkType',true], 'CH_URL'=>['URL HTTP ou HTTPS','url'],
            'N_EQU_ID'=>['Équipement','equipment'], 'N_SIT_ID'=>['Site','site'], 'N_SER_ID'=>['Service','service'],
        ]],
        'linkType' => ['T_LINKTYPE', 'LKT', 'Types de lien', [
            'CH_NAME'=>['Nom','required'], 'CH_ICON'=>['Icône Font Awesome','icon'],
        ]],
        'plan' => ['T_PLAN', 'PLN', 'Plans', [
            'CH_NAME'=>['Nom','required'], 'N_SIT_ID'=>['Site','site'], 'N_ZON_ID'=>['Zone ou sous-zone','zone'],
        ]],
        'planItem' => ['T_PLANITEM', 'PLI', 'Positions sur plan', [
            'N_PLN_ID'=>['Plan','plan',true], 'N_EQU_ID'=>['Équipement','equipment',true],
            'N_X'=>['Position X','geometry'], 'N_Y'=>['Position Y','geometry'], 'N_WIDTH'=>['Largeur','geometry'],
            'N_HEIGHT'=>['Hauteur','geometry'], 'N_ROTATION'=>['Rotation','geometry'],
        ]],
        'equipmentType' => ['T_EQUIPMENTTYPE', 'EQT', 'Types d’équipement', [
            'CH_NAME'=>['Nom','required'],
        ]],
        'relation' => ['T_RELATION', 'REL', 'Relations', [
            'N_EQU_SOURCE_ID'=>['Équipement de départ','equipment',true], 'N_RET_ID'=>['Type de relation','relationType',true],
            'N_EQU_TARGET_ID'=>['Équipement de destination','equipment',true], 'CH_DESCRIPTION'=>['Description','long'],
        ]],
        'relationType' => ['T_RELATIONTYPE', 'RET', 'Types de relation', [
            'CH_NAME'=>['Nom','required'], 'CH_INVERSE'=>['Libellé inverse','text'], 'CH_KIND'=>['Catégorie','kind'],
        ]],
    ];

    public const CHOICES = [
        'counterSource'=>['pending'=>'À renseigner', 'snmp'=>'SNMP en lecture seule', 'switch'=>'Compteurs du switch'],
        'disposition'=>['in_service'=>'En service', 'stock'=>'En stock', 'disconnected'=>'Déconnecté', 'planned'=>'Prévu', 'unknown'=>'Inconnu'],
        'checkKind'=>['ping'=>'Ping', 'tcp'=>'Port (SMB, NFS, SSH…)', 'http'=>'URL'],
        'checkInterval'=>['1m'=>'Toutes les minutes', '5m'=>'Toutes les 5 minutes', '15m'=>'Tous les quarts d’heure', '1h'=>'Toutes les heures'],
        'checkTls'=>['verify'=>'Vérifier', 'ignore'=>'Accepter un certificat non reconnu'],
        'kind'=>['declared'=>'Relation déclarée', 'hosting'=>'Hébergement VM', 'physical'=>'Connexion physique',
            'virtual'=>'Liaison virtuelle', 'planned'=>'Relation prévue'],
    ];

    public static function connection(array $config, string $actor, bool $write=false): PDO
    {
        CowprodPhpSocle::chargerPourCatalogue($config['socle'], $actor);
        return Store::connect($config, $write ? 'business_write' : 'business_read');
    }

    public static function rows(PDO $db, string $section): array
    {
        [$table,$prefix]=self::TABLES[$section];
        if ($section==='equipment') {
            $rows=oRs('',__DIR__.'/inventoryEquipment.sql','',false,'',$db);
        } else {
            $rows=oRs("SELECT * FROM $table WHERE {$prefix}_N_MID IS NULL AND {$prefix}_DT_SUPPRESSION IS NULL
                ORDER BY {$prefix}_N_ORDER,{$prefix}_N_ID",'','',false,'',$db);
        }
        return array_column($rows,null,$prefix.'_N_ID');
    }

    public static function equipmentRelations(PDO $oConn, int $nEquipment): array
    {
        $aRows=oRs('',__DIR__.'/equipmentRelations.sql','EQU_ID='.prepNum2Update($nEquipment),false,'',$oConn);
        return array_column($aRows,null,'REL_N_ID');
    }

    public static function zoneTree(array $aZones, ?int $nExcluded = null): array
    {
        $aChildren = [];
        foreach ($aZones as $nId => $aZone) {
            $nSite = (int)$aZone['ZON_N_SIT_ID'];
            $nParent = (int)$aZone['ZON_N_ZON_ID'];
            if ($nParent !== 0 && (int)($aZones[$nParent]['ZON_N_SIT_ID'] ?? 0) !== $nSite)
                $nParent = 0;
            $aChildren[$nSite][$nParent][] = $nId;
        }

        $aTree = [];
        foreach ($aChildren as $nSite => $aBranches) {
            $aSiteZones = [];
            $walk = static function (int $nParent, array $aPath) use (&$walk, &$aSiteZones, $aBranches, $aZones, $nExcluded): void {
                foreach ($aBranches[$nParent] ?? [] as $nId) {
                    if ($nId === $nExcluded)
                        continue;
                    $aZonePath = [...$aPath, $aZones[$nId]['ZON_CH_NAME']];
                    $aSiteZones[$nId] = $aZonePath;
                    $walk($nId, $aZonePath);
                }
            };
            $walk(0, []);
            $aTree[$nSite] = $aSiteZones;
        }
        return $aTree;
    }

    public static function token(int $id,string $section,string $key): string
    {
        return encrypt($section.':'.$id,$key);
    }

    public static function id(mixed $token,string $section,string $key): ?int
    {
        if ($token===null || $token==='' || $token==='null')
            return null;
        $plain=is_string($token) && strlen($token)<512 ? decrypt($token,$key) : false;
        if (!is_string($plain) || !preg_match('/^'.preg_quote($section,'/').':([1-9][0-9]{0,9})$/D',$plain,$id))
            throw new InvalidArgumentException('Identifiant d’inventaire invalide.');
        return (int)$id[1];
    }

    public static function mac(mixed $value): ?string
    {
        if (!is_string($value))
            return null;
        $mac=strtolower(trim($value));
        return preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/D',$mac) && !(hexdec(substr($mac,0,2))&1)
            && $mac!=='00:00:00:00:00:00' ? $mac : null;
    }

    public static function label(string $section,array $row): string
    {
        $prefix=self::TABLES[$section][1];
        return (string)($row['EQU_CH_LABEL']??$row[$prefix.'_CH_NAME']??'Relation');
    }

    public static function signature(string $sActor): string
    {
        $aPrevious=$_SESSION??null;
        $_SESSION=['logged'=>'1','sUser'=>$sActor];
        try {
            return sSignature();
        } finally {
            if ($aPrevious===null)
                unset($_SESSION);
            else
                $_SESSION=$aPrevious;
        }
    }

    public static function transaction(PDO $db,string $actor,callable $operation): mixed
    {
        if ((int)$db->query("SELECT GET_LOCK('devmcp_lab_inventory',5)")->fetchColumn()!==1)
            throw new RuntimeException('Inventaire occupé.');
        $previous=$_SESSION??null;
        $_SESSION=['logged'=>'1','sUser'=>$actor];
        try {
            $db->beginTransaction();
            $result=$operation();
            $db->commit();
            return $result;
        } finally {
            if ($db->inTransaction())
                $db->rollBack();
            if ($previous===null)
                unset($_SESSION);
            else
                $_SESSION=$previous;
            $db->query("SELECT RELEASE_LOCK('devmcp_lab_inventory')");
        }
    }

    public static function brandId(PDO $db, string $name): int
    {
        $id=getField('BRD_N_ID','T_BRAND','WHERE BRD_CH_CURRENTNAME='.prepString2Update(trim($name)).' COLLATE utf8mb4_unicode_ci',$db);
        return $id?(int)$id:self::save($db,'brand',null,['CH_NAME'=>$name]);
    }

    public static function save(PDO $db,string $section,?int $id,array $values,bool $brandMigration=false): int
    {
        [$table,$prefix,,$fields]=self::TABLES[$section];
        $old=$id===null ? [] : (self::rows($db,$section)[$id]??throw new InvalidArgumentException('Fiche indisponible.'));
        $data=[];
        foreach ($fields as $field=>[$label,$mode]) {
            $type=$fields[$field];
            $value=$values[$field]??$old[$prefix.'_'.$field]??null;
            if (array_key_exists($field,$values) && $values[$field]===null)
                $value=null;
            if (isset(self::TABLES[$mode])) {
                if ($value!==null && (!is_int($value) || !isset(self::rows($db,$mode)[$value])))
                    throw new InvalidArgumentException($label.' est indisponible.');
                if ($value===null && ($type[2]??false))
                    throw new InvalidArgumentException($label.' est obligatoire.');
            } elseif ($mode==='port') {
                if ($value==='') $value=null;
                if ($value!==null && (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value<1 || (int)$value>65535))
                    throw new InvalidArgumentException('Port invalide.');
                $value=$value===null?null:(int)$value;
            } elseif ($mode==='url') {
                if (!is_string($value) || strlen($value)>2048 || !filter_var($value,FILTER_VALIDATE_URL)
                    || !in_array(strtolower(parse_url($value,PHP_URL_SCHEME)),['http','https'],true)
                    || parse_url($value,PHP_URL_USER)!==null)
                    throw new InvalidArgumentException('URL HTTP ou HTTPS sans identifiants requise.');
            } elseif ($mode==='macAddress') {
                if (array_key_exists($field,$values)) {
                    $mac=self::mac($value);
                    if ($value!==null && $value!=='' && $mac===null)
                        throw new InvalidArgumentException('Adresse MAC invalide.');
                    $value=$mac;
                }
            } elseif ($mode==='switchPort') {
                if ($value==='') $value=null;
                if ($value!==null && (!is_string($value) || !preg_match('~^[A-Za-z0-9 _.:/-]{1,64}$~D',$value)))
                    throw new InvalidArgumentException('Nom de port invalide.');
            } elseif ($mode==='icon' || $mode==='short') {
                if ($value==='') $value=null;
                if ($value!==null && (!is_string($value) || !preg_match('/^[A-Za-z0-9 _.-]{1,32}$/D',$value)))
                    throw new InvalidArgumentException($label.' est invalide.');
            } elseif ($mode==='geometry') {
                if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)
                    || !is_finite((float)$value))
                    throw new InvalidArgumentException($label.' est invalide.');
                $value=round((float)$value,3);
            } elseif (isset(self::CHOICES[$mode])) {
                $value??=array_key_first(self::CHOICES[$mode]);
                if (!is_string($value) || !isset(self::CHOICES[$mode][$value]))
                    throw new InvalidArgumentException($label.' est invalide.');
            } else {
                if ($value!==null && (!is_string($value) || !isUTF8($value) || mb_strlen($value)>($mode==='long'?4000:255)))
                    throw new InvalidArgumentException($label.' est invalide.');
                $value=$value===null ? null : (trim($value)!==''?trim($value):null);
                if ($mode==='required' && $value===null)
                    throw new InvalidArgumentException($label.' est obligatoire.');
            }
            $data[$field]=$value;
        }

        self::checkRelations($db,$section,$id,$old,$data);
        if ($section==='brand') {
            $duplicate=getField('BRD_N_ID','T_BRAND','WHERE BRD_CH_CURRENTNAME='.prepString2Update($data['CH_NAME']).' COLLATE utf8mb4_unicode_ci'
                .' AND BRD_N_ID<>'.prepNum2Update($id??0),$db);
            if ($duplicate)
                throw new InvalidArgumentException('Cette marque existe déjà.');
        }
        // Clear the old free text once a brand is explicitly selected, including a clear.
        if ($section==='equipment' && array_key_exists('N_BRD_ID',$values) && !$brandMigration)
            $data['CH_BRAND']=null;
        $changes=[];
        foreach ($data as $field=>$value) {
            $column=$prefix.'_'.$field;
            $previous=$old[$column]??null;
            if ($previous!==null && str_starts_with($field,'N_'))
                $previous=($fields[$field][1]??null)==='geometry'?(float)$previous:(int)$previous;
            if ($old===[] || $value!==$previous)
                $changes[$column]=$value===null || str_starts_with($field,'N_') ? prepNum2Update($value) : prepString2Update($value);
        }
        if ($changes===[])
            return $id;
        if ($id!==null) {
            historiseTable($table,$prefix,$id,$db);
        } else {
            if (in_array($section,['zone','relation','plan','planItem','link','service','interface','check'],true)) {
                // Required foreign keys prevent creating an empty row with getIdConPdo().
                $db->exec('INSERT INTO '.$table.' ('.implode(',',array_keys($changes)).') VALUES ('.implode(',',$changes).')');
                $id=(int)$db->lastInsertId();
            } else {
                $id=(int)getIdConPdo($table,$prefix.'_CH_NAME',$data['CH_NAME'],$db);
            }
            $order=(int)getField('MAX('.$prefix.'_N_ORDER)',$table,'WHERE '.$prefix.'_N_MID IS NULL',$db);
            $changes[$prefix.'_N_ORDER']=prepNum2Update($order+10);
            $changes[$prefix.'_DT_CREATION']='UTC_TIMESTAMP(6)';
            $changes[$prefix.'_CH_CREATION']=prepString2Update(sSignature());
        }
        $assignments=[];
        foreach ($changes as $column=>$value)
            $assignments[]=$column.'='.$value;
        $db->exec('UPDATE '.$table.' SET '.implode(',',$assignments).' WHERE '.$prefix.'_N_ID='.prepNum2Update($id));
        return $id;
    }

    private static function checkRelations(PDO $db,string $section,?int $id,array $old,array $data): void
    {
        if (in_array($section,['zone','equipment'],true)) {
            $zone=$data['N_ZON_ID'];
            $zones=self::rows($db,'zone');
            if ($section==='zone' && $id!==null && (int)$old['ZON_N_SIT_ID']!==$data['N_SIT_ID'])
                throw new InvalidArgumentException('Crée une zone sur le nouveau site, puis déplace les équipements.');
            if ($zone!==null && (int)$zones[$zone]['ZON_N_SIT_ID']!==$data['N_SIT_ID'])
                throw new InvalidArgumentException('La zone doit appartenir au site sélectionné.');
            if ($section==='zone') {
                $visited=$id===null?[]:[$id=>true];
                for ($parent=$zone;$parent!==null;$parent=isset($zones[$parent]['ZON_N_ZON_ID'])?(int)$zones[$parent]['ZON_N_ZON_ID']:null) {
                    if (isset($visited[$parent]))
                        throw new InvalidArgumentException('Cette zone créerait une boucle.');
                    $visited[$parent]=true;
                }
            }
        }
        if ($section==='check')
            Checks::validate($data);
        if ($section==='interface' && $data['N_EQU_ID']===$data['N_EQU_SWITCH_ID'])
            throw new InvalidArgumentException('Choisis un autre équipement pour le switch.');
        if ($section==='link' && count(array_filter([$data['N_SIT_ID'],$data['N_EQU_ID'],$data['N_SER_ID']]))!==1)
            throw new InvalidArgumentException('Choisis un équipement, un site ou un service pour ce lien.');
        if ($section==='plan' && (($data['N_SIT_ID']===null)===($data['N_ZON_ID']===null)))
            throw new InvalidArgumentException('Choisis un site ou une zone pour ce plan.');
        if ($section==='planItem') {
            if ($data['N_X']<0 || $data['N_Y']<0 || $data['N_WIDTH']<3 || $data['N_HEIGHT']<3
                || $data['N_X']+$data['N_WIDTH']>100.00001 || $data['N_Y']+$data['N_HEIGHT']>100.00001
                || abs($data['N_ROTATION'])>360)
                throw new InvalidArgumentException('Cette position ou taille dépasse les limites du plan.');
            $plan=self::rows($db,'plan')[$data['N_PLN_ID']];
            $equipment=self::rows($db,'equipment')[$data['N_EQU_ID']];
            if (($plan['PLN_N_SIT_ID']!==null && $plan['PLN_N_SIT_ID']!==$equipment['EQU_N_SIT_ID'])
                || ($plan['PLN_N_ZON_ID']!==null && $plan['PLN_N_ZON_ID']!==$equipment['EQU_N_ZON_ID']))
                throw new InvalidArgumentException('Cet équipement n’est pas localisé sur ce plan.');
            $existing=getField('PLI_N_ID','T_PLANITEM','WHERE PLI_N_PLN_ID='.prepNum2Update($data['N_PLN_ID'])
                .' AND PLI_N_EQU_ID='.prepNum2Update($data['N_EQU_ID'])
                .' AND PLI_N_MID IS NULL AND PLI_DT_SUPPRESSION IS NULL AND PLI_N_ID<>'.prepNum2Update($id??0),$db);
            if ($existing)
                throw new InvalidArgumentException('Cet équipement est déjà placé sur ce plan.');
        }
        if ($section==='relationType' && $id!==null && $old['RET_CH_KIND']!==$data['CH_KIND']
            && getField('COUNT(*)','T_RELATION','WHERE REL_N_RET_ID='.prepNum2Update($id)
                .' AND REL_N_MID IS NULL AND REL_DT_SUPPRESSION IS NULL',$db))
            throw new InvalidArgumentException('Ce type est utilisé. Crée un nouveau type pour changer de catégorie.');
        if ($section!=='relation')
            return;
        $source=$data['N_EQU_SOURCE_ID'];
        $target=$data['N_EQU_TARGET_ID'];
        $type=$data['N_RET_ID'];
        if ($source===$target)
            throw new InvalidArgumentException('Choisis deux équipements distincts.');
        $types=self::rows($db,'relationType');
        $hosting=$types[$type]['RET_CH_KIND']==='hosting';
        $parent=[];
        foreach (self::rows($db,'relation') as $relationId=>$relation) {
            if ((int)$relationId===$id)
                continue;
            $from=(int)$relation['REL_N_EQU_SOURCE_ID'];
            $to=(int)$relation['REL_N_EQU_TARGET_ID'];
            $relationType=(int)$relation['REL_N_RET_ID'];
            if ($source===$from && $target===$to && $type===$relationType)
                throw new InvalidArgumentException('Cette relation existe déjà.');
            if ($hosting && ($types[$relationType]['RET_CH_KIND']??'')==='hosting') {
                if ($to===$target)
                    throw new InvalidArgumentException('Cette machine a déjà un hyperviseur.');
                $parent[$to]=$from;
            }
        }
        if ($hosting) {
            $visited=[$target=>true];
            for ($ancestor=$source;$ancestor!==null;$ancestor=$parent[$ancestor]??null) {
                if (isset($visited[$ancestor]))
                    throw new InvalidArgumentException('Cet hébergement créerait une boucle.');
                $visited[$ancestor]=true;
            }
        }
    }

    public static function archive(PDO $db,string $section,int $id): void
    {
        $item=self::rows($db,$section)[$id]??throw new InvalidArgumentException('Fiche indisponible.');
        if ($section==='equipment' && ($item['EQU_CH_LOCALKEY']!==null || $item['EQU_CH_MACHINE_ID']!==null))
            throw new InvalidArgumentException('Cette fiche appartient au registre devMCP.');
        foreach (self::TABLES as $target=>[$table,$prefix,,$fields]) {
            foreach ($fields as $field=>[,$mode]) {
                if ($mode===$section && getField('COUNT(*)',$table,'WHERE '.$prefix.'_'.$field.'='.prepNum2Update($id)
                    .' AND '.$prefix.'_N_MID IS NULL AND '.$prefix.'_DT_SUPPRESSION IS NULL',$db))
                    throw new InvalidArgumentException('Des fiches utilisent encore cette entrée.');
            }
        }
        [$table,$prefix]=self::TABLES[$section];
        $db->exec('UPDATE '.$table.' SET '.$prefix.'_DT_SUPPRESSION=UTC_TIMESTAMP(6),'.$prefix.'_CH_SUPPRESSION='
            .prepString2Update(sSignature()).' WHERE '.$prefix.'_N_ID='.prepNum2Update($id));
    }
}
