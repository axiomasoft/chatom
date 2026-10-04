from pathlib import Path
import json
import re

root = Path(__file__).resolve().parents[4]
serializers = [
    root / 'packages/core/src/Events',
    root / 'packages/broadcasting/src/Internal/Pipeline',
    root / 'packages/broadcasting/src/Internal/Services',
    root / 'packages/core/src/Realtime/Internal/Services',
    root / 'packages/webhooks/src/Internal/Jobs/DeliverWebhook.php',
]
pattern = re.compile(r"'(?:event_id|actor_id|origin)'\s*=>")
problems = []
for source in serializers:
    files = source.rglob('*.php') if source.is_dir() else [source]
    for file in files:
        if pattern.search(file.read_text()):
            problems.append(str(file.relative_to(root)))

def check_schema(value, path):
    if isinstance(value, dict):
        if value.get('additionalProperties') is False:
            problems.append(path + ': additionalProperties false')
        forbidden = {'event', 'event_id', 'occurred_at', 'space', 'actor_id', 'origin', 'sender_id', 'user_id', 'reader_id'}
        for key in forbidden & value.get('properties', {}).keys():
            problems.append(path + ': legacy property ' + key)
        for child in value.values():
            check_schema(child, path)
    elif isinstance(value, list):
        for child in value:
            check_schema(child, path)

schemas = list((root / 'packages/core/resources/contracts/events').glob('*.json'))
schemas.append(root / 'packages/core/resources/contracts/json-schema/actor-ref.json')
for schema in schemas:
    check_schema(json.loads(schema.read_text()), str(schema.relative_to(root)))
assert not problems, '\n'.join(problems)
print('PASS: event serializers have no legacy emitted map keys; all event/ActorRef schemas are open and have no legacy properties.')
