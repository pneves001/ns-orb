import 'dart:convert';
import 'dart:io';

import 'package:ns_orb_dart/ns_orb.dart';
import 'package:test/test.dart';

void main() {
  test('IOR NSIOR and corbaloc roundtrip', () {
    const ior = Ior(
      typeId: 'IDL:Demo/Greeter:1.0',
      orbId: 'daravel-orb',
      objectKey: 'Greeter',
      channel: 'orb.node.daravel-orb',
      profiles: [
        {
          'transport': 'reverb',
          'scheme': 'http',
          'host': '127.0.0.1',
          'port': 8080,
          'app_key': 'ns-orb-key',
        }
      ],
    );

    final encoded = ior.encode();
    expect(encoded, startsWith('NSIOR:'));

    final parsed = Ior.parse(encoded);
    expect(parsed.orbId, 'daravel-orb');
    expect(parsed.objectKey, 'Greeter');
    expect(parsed.toCorbaloc(), 'corbaloc:reverb://ns-orb-key@127.0.0.1:8080/daravel-orb/Greeter');

    final fromCorbaloc = Ior.parse(parsed.toCorbaloc());
    expect(fromCorbaloc.orbId, 'daravel-orb');
    expect(fromCorbaloc.objectKey, 'Greeter');
  });

  test('ORB + POA + CosNaming + InterOrb over InMemoryOrbTransport', () async {
    InMemoryOrbTransport.resetBus('dart-bus');
    final serverOrb = Orb(orbId: 'server-dart', transport: InMemoryOrbTransport('dart-bus'));
    final clientOrb = Orb(orbId: 'client-dart', transport: InMemoryOrbTransport('dart-bus'));

    final greeterIor = serverOrb.activateServant(
      'Greeter',
      DynamicServant('IDL:Demo/Greeter:1.0', {
        'sayHello': (args) => 'Hello, ${args[0]} from Daravel ORB!',
      }),
    );

    final provider = DaravelOrbServiceProvider(orbId: 'server-dart');
    final naming = await provider.mountNamingServer(serverOrb);
    naming.rebind('prod/Greeter', greeterIor.encode());

    await serverOrb.init();
    await clientOrb.init();

    final proxy = await clientOrb.naming().resolve('prod/Greeter');
    final reply = await proxy.invoke('sayHello', ['Philip']);
    expect(reply, 'Hello, Philip from Daravel ORB!');

    // Inter-ORB ping test
    final bridge = InterOrbBridge(clientOrb);
    bridge.registerPeer(OrbPeer(
      alias: 'server',
      orbId: 'server-dart',
      transport: InMemoryOrbTransport('dart-bus'),
    ));
    final serverBridge = InterOrbBridge(serverOrb);
    await serverBridge.start();
    final pong = await bridge.pingPeer('server');
    expect(pong['orb_id'], 'server-dart');
  });

  test('Live Reverb Pusher v7 WebSocket loopback', () async {
    final sockets = <WebSocket>[];
    final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    server.listen((req) async {
      if (WebSocketTransformer.isUpgradeRequest(req)) {
        final ws = await WebSocketTransformer.upgrade(req);
        sockets.add(ws);
        ws.add(jsonEncode({
          'event': 'pusher:connection_established',
          'data': jsonEncode({'socket_id': '101.202', 'activity_timeout': 30}),
        }));
        ws.listen((raw) {
          final frame = jsonDecode(raw as String) as Map<String, dynamic>;
          if (frame['event'] == 'client-giop') {
            final channel = frame['channel'] as String;
            final payload = jsonEncode({
              'event': 'giop.message',
              'channel': channel,
              'data': frame['data'],
            });
            for (final s in sockets) {
              if (s != ws) s.add(payload);
            }
          }
        });
      }
    });

    final txA = ReverbWebSocketTransport(
      host: '127.0.0.1',
      port: server.port,
      dispatchMode: 'websocket',
    );
    final txB = ReverbWebSocketTransport(
      host: '127.0.0.1',
      port: server.port,
      dispatchMode: 'websocket',
    );

    final orbA = Orb(orbId: 'ws-server', transport: txA);
    final orbB = Orb(orbId: 'ws-client', transport: txB);

    final ior = orbA.activateServant(
      'Echo',
      DynamicServant('IDL:Demo/Echo:1.0', {
        'ping': (args) => 'pong:${args[0]}',
      }),
    );

    await orbA.init();
    await orbB.init();

    final res = await orbB.stringToObject(ior.encode()).invoke('ping', ['reverb']);
    expect(res, 'pong:reverb');

    await orbA.shutdown();
    await orbB.shutdown();
    await server.close(force: true);
  });

  test('Dart EventChannel pub/sub with wildcards and pull buffer', () async {
    InMemoryOrbTransport.resetBus('dart-evt-bus');
    final pubOrb = Orb(orbId: 'dart-pub', transport: InMemoryOrbTransport('dart-evt-bus'));
    final subOrb = Orb(orbId: 'dart-sub', transport: InMemoryOrbTransport('dart-evt-bus'));

    final received = <OrbEvent>[];
    await subOrb.events().subscribe('orders.*', (evt) {
      received.add(evt);
    });

    await pubOrb.events().publish('orders.created', {'id': 55});
    expect(received.length, 1);
    expect(received.first.topic, 'orders.created');
    expect((received.first.payload as Map)['id'], 55);
    expect(subOrb.events().pull('orders.*').length, 1);
  });

  test('Dart AVStreams MMDevice + StreamCtrl + MediaFrame streaming', () async {
    InMemoryOrbTransport.resetBus('dart-av-bus');
    final srcOrb = Orb(orbId: 'dart-av-src', transport: InMemoryOrbTransport('dart-av-bus'));
    final sinkOrb = Orb(orbId: 'dart-av-sink', transport: InMemoryOrbTransport('dart-av-bus'));
    final ctrlOrb = Orb(orbId: 'dart-av-ctrl', transport: InMemoryOrbTransport('dart-av-bus'));

    final cam = srcOrb.av().createMMDevice('cam', 'source');
    final player = sinkOrb.av().createMMDevice('player', 'sink');

    await srcOrb.init();
    await sinkOrb.init();
    await ctrlOrb.init();

    final ctrl = ctrlOrb.av().streamCtrl();
    final binding = await ctrl.bindDevs(
      srcOrb.av().deviceIor('cam'),
      sinkOrb.av().deviceIor('player'),
      const StreamQoS(
        streamName: 'dart-stream',
        flows: [QoS(flowName: 'audio', mediaType: 'audio', codec: 'opus')],
      ),
    );

    final streamId = binding['stream_id'] as String;
    final frames = <MediaFrame>[];
    player.endpoint(streamId)!.onFrame((f) => frames.add(f));

    await ctrl.start(streamId);
    await cam.endpoint(streamId)!.pushFrame(MediaFrame.fromBytes(
      streamId: streamId,
      flowName: 'audio',
      mediaType: 'audio',
      sequence: 1,
      codec: 'opus',
      bytes: [1, 2, 3, 4],
    ));

    expect(frames.length, 1);
    expect(frames.first.toBytes(), [1, 2, 3, 4]);
  });
}
