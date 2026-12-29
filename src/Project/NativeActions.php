<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;

use InvalidArgumentException;

/** Shared by the server, the standalone agent and its broker. */
final class NativeActions
{
    public const ACTIONS = [
        'rust.capabilities'=>'Rustup, Rust, Cargo, cibles installées et dépendances système.',
        'rust.build'=>'Compiler un manifeste Cargo du workspace, puis consulter artifact_list.',
        'rust.check'=>'Vérifier le code et retourner les diagnostics Cargo.',
        'rust.test'=>'Exécuter les tests du package ou du workspace.',
        'rust.run'=>'Compiler et lancer un binaire natif avec un tableau d’arguments.',
        'usb.inventory'=>'Inventaire USB en lecture seule, sans ouverture des interfaces.',
        'audio.inventory'=>'Inventaire Core Audio en lecture seule sur macOS.',
    ];

    public static function schema(string $action): array
    {
        if (!isset(self::ACTIONS[$action])) throw new InvalidArgumentException('Unknown native action');
        $props=[];
        if (in_array($action,['rust.build','rust.check','rust.run','rust.test'],true)) {
            $props=[
                'manifest_path'=>['type'=>'string','default'=>'Cargo.toml','description'=>'Chemin relatif vers un Cargo.toml du projet.'],
                'package'=>['type'=>'string','pattern'=>'^[a-zA-Z0-9_][a-zA-Z0-9_-]*$'],
                'profile'=>['type'=>'string','enum'=>['debug','release'],'default'=>'debug'],
                'target'=>['type'=>'string','pattern'=>'^[a-zA-Z0-9_]+(-[a-zA-Z0-9_.]+)+$'],
                'timeout'=>['type'=>'integer','minimum'=>1,'maximum'=>480,'default'=>300],
            ];
            if ($action!=='rust.run') $props['workspace']=['type'=>'boolean','default'=>false];
            if ($action==='rust.run') $props['bin']=$props['package'];
            if (in_array($action,['rust.test','rust.run'],true)) $props['args']=['type'=>'array','items'=>['type'=>'string']];
        }
        return ['type'=>'object','properties'=>$props ?: new \stdClass(),'additionalProperties'=>false];
    }

    public static function validate(string $action,array $args): array
    {
        $props=(array)self::schema($action)['properties'];
        foreach ($args as $k=>$v) {
            if (!isset($props[$k])) throw new InvalidArgumentException("Unknown $action option: $k");
            $rule=$props[$k];
            $valid=match($rule['type']) {
                'integer'=>is_int($v) && $v>=1 && $v<=480,
                'boolean'=>is_bool($v),
                'array'=>is_array($v) && array_is_list($v) && !array_filter($v,static fn($s)=>!is_string($s)||str_contains($s,"\0")),
                default=>is_string($v) && (!isset($rule['pattern']) || preg_match('~'.$rule['pattern'].'~D',$v))
                    && (!isset($rule['enum']) || in_array($v,$rule['enum'],true)),
            };
            if (!$valid) throw new InvalidArgumentException("Invalid $action option: $k");
        }
        if (!empty($args['workspace']) && isset($args['package'])) throw new InvalidArgumentException('Choose workspace or package');
        if (isset($args['manifest_path']) && basename(RemoteProjectPackage::path($args['manifest_path']))!=='Cargo.toml')
            throw new InvalidArgumentException('Expected a relative Cargo.toml path');
        return $args;
    }
}
