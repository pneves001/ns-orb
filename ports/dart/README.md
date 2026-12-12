# ns_orb_dart (Daravel Port)

CORBA-inspired Object Request Broker (ORB) for **Dart 3** and **Daravel** (`daravel` / `daravel_reverb`), speaking the `NS-GIOP/1.0` protocol over Laravel/Daravel Reverb WebSockets (`Pusher v7`).

## Usage with Daravel

```dart
import 'package:ns_orb_dart/ns_orb.dart';

Future<void> main() async {
  final provider = DaravelOrbServiceProvider(
    orbId: 'daravel-billing',
    host: '127.0.0.1',
    port: 8080,
    appId: 'ns-orb',
    appKey: 'ns-orb-key',
    appSecret: 'ns-orb-secret',
  );

  final orb = provider.createOrb();
  final ior = orb.activateServant(
    'Greeter',
    DynamicServant('IDL:Demo/Greeter:1.0', {
      'sayHello': (args) => {'message': 'Hello ${args[0]}', 'timestamp': DateTime.now().millisecondsSinceEpoch},
    }),
  );

  await orb.init();
  print('Serving at ${ior.toCorbaloc()}');
}
```
