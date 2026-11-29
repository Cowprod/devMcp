<?php
// Private deployment path: /etc/devmcp-admin/lab-monitor-proxmox.php
return [[
    'name'=>'hypervisor.example.invalid', // Name from the TLS certificate.
    'ip'=>'192.0.2.10',
    'ca'=>'/etc/devmcp-admin/proxmox-example-ca.pem',
    'token'=>'monitor@pve!telemetry=EXAMPLE',
    'equipment'=>[
        'node/hypervisor.example.invalid'=>[1,'hypervisor.example.invalid'],
        'qemu/100'=>[2,'example-vm'],
    ],
]];
