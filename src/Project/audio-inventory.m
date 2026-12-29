#import <Foundation/Foundation.h>
#import <CoreAudio/CoreAudio.h>

static BOOL readProperty(AudioObjectID id_, AudioObjectPropertySelector key, void *p, UInt32 size) {
    AudioObjectPropertyAddress addr={key,kAudioObjectPropertyScopeGlobal,kAudioObjectPropertyElementMain};
    return AudioObjectGetPropertyData(id_,&addr,0,NULL,&size,p)==noErr;
}
static NSString *name(AudioObjectID obj, AudioObjectPropertySelector key) {
    CFStringRef s=NULL;
    if (!readProperty(obj,key,&s,sizeof(s)) || !s) return @"";
    return CFBridgingRelease(s);
}
static unsigned channels(AudioObjectID obj,AudioObjectPropertyScope scope) {
    AudioObjectPropertyAddress addr={kAudioDevicePropertyStreamConfiguration,scope,kAudioObjectPropertyElementMain};
    UInt32 size=0;
    if(AudioObjectGetPropertyDataSize(obj,&addr,0,NULL,&size)!=noErr || !size) return 0;
    AudioBufferList *b=calloc(1,size);
    unsigned total=0;
    if(b && AudioObjectGetPropertyData(obj,&addr,0,NULL,&size,b)==noErr)
        for(UInt32 i=0;i<b->mNumberBuffers;i++)total+=b->mBuffers[i].mNumberChannels;
    free(b);
    return total;
}
int main(void) { @autoreleasepool {
    AudioObjectPropertyAddress addr={kAudioHardwarePropertyDevices,kAudioObjectPropertyScopeGlobal,kAudioObjectPropertyElementMain};
    UInt32 size=0;
    AudioObjectID sys=kAudioObjectSystemObject;
    if(AudioObjectGetPropertyDataSize(sys,&addr,0,NULL,&size)!=noErr) return 1;
    NSMutableData *ids=[NSMutableData dataWithLength:size];
    if(size && !readProperty(sys,addr.mSelector,ids.mutableBytes,size)) return 2;
    AudioDeviceID inID=0,outID=0;
    readProperty(sys,kAudioHardwarePropertyDefaultInputDevice,&inID,sizeof(inID));
    readProperty(sys,kAudioHardwarePropertyDefaultOutputDevice,&outID,sizeof(outID));
    NSMutableArray *devices=[NSMutableArray array];
    for(UInt32 i=0;i<size/sizeof(AudioDeviceID);i++){
        AudioDeviceID d=((AudioDeviceID *)ids.bytes)[i];
        Float64 rate=0;
        readProperty(d,kAudioDevicePropertyNominalSampleRate,&rate,sizeof(rate));
        [devices addObject:@{@"id":@(d),@"uid":name(d,kAudioDevicePropertyDeviceUID),@"name":name(d,kAudioObjectPropertyName),
          @"manufacturer":name(d,kAudioObjectPropertyManufacturer),@"sample_rate":@(rate),
          @"input_channels":@(channels(d,kAudioObjectPropertyScopeInput)),@"output_channels":@(channels(d,kAudioObjectPropertyScopeOutput)),
          @"default_input":@(inID==d),@"default_output":@(outID==d)}];
    }
    NSData *data=[NSJSONSerialization dataWithJSONObject:@{@"devices":devices} options:0 error:nil];
    if(!data)return 3;
    fwrite(data.bytes,1,data.length,stdout);
    return 0;
}}
