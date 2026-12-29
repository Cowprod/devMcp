/* Read descriptors only. No handle, claiming, detach, control transfer or reset. */
#include <libusb.h>
#include <stdio.h>
int main(void) {
    libusb_context *ctx=NULL;
    libusb_device **devices=NULL;
    if (libusb_init(&ctx)!=0) return 1;
    ssize_t n=libusb_get_device_list(ctx,&devices);
    if(n<0) {libusb_exit(ctx); return 2;}
    printf("{\"devices\":[");
    int first=1;
    for(ssize_t i=0;i<n;i++) {
        struct libusb_device_descriptor d;
        libusb_device *dev=devices[i];
        if(libusb_get_device_descriptor(dev,&d)) continue;
        printf("%s{\"vid\":\"%04x\",\"pid\":\"%04x\",\"bus\":%u,\"address\":%u,"
               "\"descriptor\":{\"bcdUSB\":%u,\"bcdDevice\":%u,\"class\":%u,\"subclass\":%u,"
               "\"protocol\":%u,\"max_packet_size0\":%u,\"manufacturer_index\":%u,"
               "\"product_index\":%u,\"serial_index\":%u},\"configurations\":[",
               first?"":",",d.idVendor,d.idProduct,libusb_get_bus_number(dev),libusb_get_device_address(dev),
               d.bcdUSB,d.bcdDevice,d.bDeviceClass,d.bDeviceSubClass,d.bDeviceProtocol,d.bMaxPacketSize0,
               d.iManufacturer,d.iProduct,d.iSerialNumber);
        first=0;
        for(int j=0;j<d.bNumConfigurations;j++){
            struct libusb_config_descriptor *c=NULL;
            if(j) putchar(',');
            int err=libusb_get_config_descriptor(dev,j,&c);
            if(err){printf("{\"error\":\"%s\"}",libusb_error_name(err));continue;}
            printf("{\"value\":%u,\"attributes\":%u,\"max_power\":%u,\"interfaces\":[",
                   c->bConfigurationValue,c->bmAttributes,c->MaxPower);
            int start=1;
            for(int k=0;k<c->bNumInterfaces;k++) for(int a=0;a<c->interface[k].num_altsetting;a++){
                const struct libusb_interface_descriptor *it=&c->interface[k].altsetting[a];
                printf("%s{\"number\":%u,\"alternate\":%u,\"class\":%u,\"subclass\":%u,\"protocol\":%u,\"endpoints\":[",
                       start?"":",",it->bInterfaceNumber,it->bAlternateSetting,it->bInterfaceClass,it->bInterfaceSubClass,it->bInterfaceProtocol);
                start=0;
                for(int l=0;l<it->bNumEndpoints;l++){
                    const struct libusb_endpoint_descriptor *ep=&it->endpoint[l];
                    printf("%s{\"address\":\"0x%02x\",\"direction\":\"%s\",\"attributes\":%u,\"max_packet_size\":%u,\"interval\":%u}",
                           l?",":"",ep->bEndpointAddress,ep->bEndpointAddress&0x80?"in":"out",ep->bmAttributes,ep->wMaxPacketSize,ep->bInterval);
                }
                printf("]}");
            }
            printf("]}");
            libusb_free_config_descriptor(c);
        }
        printf("]}");
    }
    printf("]}\n");
    libusb_free_device_list(devices,1);
    libusb_exit(ctx);
    return 0;
}
