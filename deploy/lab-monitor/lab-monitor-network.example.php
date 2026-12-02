<?php
// Private file: /etc/devmcp-admin/lab-monitor-network.php
return [
    1=>['host'=>'nas.example.invalid','cidr'=>'192.0.2.0/24','port'=>445,'service'=>'SMB'],
    2=>['host'=>'192.0.2.20','cidr'=>'192.0.2.0/24','port'=>8123,'service'=>'Home Assistant',
        'home_assistant'=>[
            'token_file'=>'/etc/devmcp-admin/lab-monitor-home-assistant.token',
            // With HTTPS, use the HTTPS port and set ca_file to the trusted certificate authority.
            'entities'=>[
                'cpu_percent'=>'sensor.system_monitor_processor_use',
                'temp_celsius'=>'sensor.system_monitor_processor_temperature',
                'memory_used'=>'sensor.system_monitor_memory_use',
                'memory_free'=>'sensor.system_monitor_memory_free',
                'disk_used'=>'sensor.system_monitor_disk_use',
                'disk_free'=>'sensor.system_monitor_disk_free',
            ],
        ],
    ],
];
