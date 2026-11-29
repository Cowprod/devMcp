'use strict';

const gpsContainer=document.getElementById('deviceGpsMap');
const gpsPoint=[Number(gpsContainer.dataset.latitude),Number(gpsContainer.dataset.longitude)];
const gpsAccuracy=Number(gpsContainer.dataset.accuracy);
const gpsMap=L.map(gpsContainer,{minZoom:2,maxZoom:18}).setView(gpsPoint,16);

L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{
    maxZoom:18,
    attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
}).addTo(gpsMap);
if (gpsAccuracy>0) {
    const area=L.circle(gpsPoint,{radius:gpsAccuracy,color:'#087950',fillOpacity:.15,interactive:false}).addTo(gpsMap);
    if (gpsAccuracy>50) gpsMap.fitBounds(area.getBounds(),{padding:[14,14],maxZoom:16});
}
const gpsPin=L.divIcon({
    className:'fs-3 text-success text-center',
    html:'<i class="fa-solid fa-location-dot" aria-hidden="true"></i>',
    iconSize:[28,36],
    iconAnchor:[14,32],
});
L.marker(gpsPoint,{icon:gpsPin,alt:'Dernière position de l’appareil',title:'Dernière position de l’appareil'}).addTo(gpsMap);
