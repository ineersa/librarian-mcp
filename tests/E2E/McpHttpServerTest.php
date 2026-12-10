<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\MemorySourceKind;
use App\Entity\ProjectHealth;
use App\Index\Source\MemoryKind;
use App\Mcp\MemoryContextResolver;
use App\Mcp\MemoryTools;
use App\ObservationalMemory\Ingest\MemoryObserveRequest;
use App\ObservationalMemory\Storage\MemoryRevision;
use App\Tests\Support\LibrarianNetworkBrowserTest;
use App\Tests\Support\ProjectSourceBrowserHelpers;
use App\Tests\Support\ProjectSourceFixture;
use Mcp\Client;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\HttpClient\Psr18Client;

final class McpHttpServerTest extends LibrarianNetworkBrowserTest
{
    use ProjectSourceBrowserHelpers;

    public function testProjectScopedMemorySearchAndRecall(): void
    {
        $this->login();
        $token = $this->regenerateMcpToken();

        $beforeA = ProjectSourceFixture::hashTree(ProjectSourceFixture::builderProjectPath('mcp-a'));
        $beforeB = ProjectSourceFixture::hashTree(ProjectSourceFixture::builderProjectPath('mcp-b'));
        // Registration uses the same authentication setting as retrieval.
        $first = $this->client(0 === self::getContainer()->getParameter('app.mcp_auth_required') ? null : $token, 'mcp-a');
        $second = null;
        $agyClient = null;
        $projectAgy = null;
        $beforeAgyProject = ProjectSourceFixture::hashTree(ProjectSourceFixture::builderProjectPath('agy-only'));
        $projectA = null;
        $projectB = null;
        try {
            self::assertSame(ProtocolVersion::V2026_07_28, $first->getProtocolVersion());
            $tools = [];
            foreach ($first->listTools()->tools as $tool) {
                $tools[$tool->name] = $tool->inputSchema;
            }
            ksort($tools);
            self::assertSame([MemoryTools::ENSURE_PROJECT, MemoryTools::SEARCH, MemoryTools::RECALL], array_keys($tools));
            self::assertEquals([
                'type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false,
            ], $tools[MemoryTools::ENSURE_PROJECT]);
            self::assertSame(MemoryTools::SEARCH_SCHEMA, $tools[MemoryTools::SEARCH]);
            self::assertSame(MemoryTools::RECALL_SCHEMA, $tools[MemoryTools::RECALL]);

            $created = $this->payload($first->callTool(MemoryTools::ENSURE_PROJECT, []));
            $projectA = (string) $created['project']['id'];
            self::assertTrue($created['created']);
            self::assertSame('mcp-a', $created['project']['name']);
            self::assertSame(ProjectHealth::Pending->value, $created['source']['state']);
            self::assertIsBool($created['index']['searchable']);
            $existing = $this->payload($first->callTool(MemoryTools::ENSURE_PROJECT, []));
            self::assertFalse($existing['created']);
            self::assertSame($created['project'], $existing['project']);

            $this->openProjectDetail($projectA);
            $this->waitForProjectHealth(ProjectHealth::Ready);
            $this->importLegacyOm($projectA, ProjectSourceFixture::defaultOmDatabasePath('mcp-a'));
            $this->waitForCommittedIndex(3);
            $projectB = $this->registerProject('MCP beta', ProjectSourceFixture::visibleProjectPath('mcp-b'));
            $this->openProjectDetail($projectB);
            $this->waitForProjectHealth(ProjectHealth::Ready);
            $this->importLegacyOm($projectB, ProjectSourceFixture::defaultOmDatabasePath('mcp-b'));
            $this->waitForCommittedIndex(3);

            $search = $this->payload($first->callTool(MemoryTools::SEARCH, ['query' => 'synthetic']));
            self::assertSame(MemoryTools::DEFAULT_LIMIT, $search['limit']);
            self::assertSame(3, $search['count']);
            self::assertSame((int) $projectA, $search['project']['id']);
            self::assertFalse($search['partial']);

            $dated = $this->payload($first->callTool(MemoryTools::SEARCH, [
                'query' => 'synthetic', 'after' => '2026-01-02', 'before' => '2026-01-02 10:30',
            ]));
            self::assertSame([ProjectSourceFixture::memoryId(MemoryKind::Observation, 2)], array_column($dated['results'], 'id'));
            self::assertSame('synthetic observation mcp-a-2', $dated['results'][0]['content']);
            self::assertSame('medium', $dated['results'][0]['importance']);

            $recalled = $this->payload($first->callTool(MemoryTools::RECALL, ['id' => substr($dated['results'][0]['id'], 0, 12)]));
            self::assertSame($dated['results'][0]['id'], $recalled['id']);
            self::assertSame('108', $recalled['session_id']);
            self::assertSame([2], array_column($recalled['events'], 'seq'));
            self::assertTrue($recalled['events'][0]['payload']['fixture']);

            $byId = array_column($search['results'], null, 'id');
            $reflectionHit = $byId[ProjectSourceFixture::memoryId(MemoryKind::Reflection, 1)];
            $reflection = $this->payload($first->callTool(MemoryTools::RECALL, [
                'id' => $reflectionHit['id'],
            ]));
            self::assertSame('108', $reflection['session_id']);
            self::assertSame([ProjectSourceFixture::memoryId(MemoryKind::Observation, 1)], $reflection['supporting_observation_ids']);
            self::assertSame([1], array_column($reflection['events'], 'seq'));

            // Same canonical IDs and OM session, but a separately configured project connection.
            $second = $this->client($token, 'mcp-b');
            $otherRegistration = $this->payload($second->callTool(MemoryTools::ENSURE_PROJECT, []));
            self::assertFalse($otherRegistration['created']);
            self::assertSame('MCP beta', $otherRegistration['project']['name']);
            $other = $this->payload($second->callTool(MemoryTools::SEARCH, ['query' => 'synthetic', 'after' => '2026-01-02']));
            self::assertSame((int) $projectB, $other['project']['id']);
            self::assertSame('synthetic observation mcp-b-2', $other['results'][0]['content']);
            $otherRecall = $this->payload($second->callTool(MemoryTools::RECALL, ['id' => $other['results'][0]['id']]));
            self::assertSame('synthetic observation mcp-b-2', $otherRecall['content']);

            // Exercise AGY-only readiness and retrieval in the same browser journey.
            $projectAgy = $this->registerProject('MCP AGY', ProjectSourceFixture::visibleProjectPath('agy-only'));
            $agyClient = $this->client($token, 'agy-only');
            $headers = [
                'Authorization' => 'Bearer '.$token,
                MemoryContextResolver::PROJECT_HEADER => ProjectSourceFixture::visibleProjectPath('agy-only'),
            ];
            $source = MemorySourceKind::Agy->value;
            $sessionId = ProjectSourceFixture::AGY_SESSION_ID;
            $beforeAgy = ProjectSourceFixture::hashTree(ProjectSourceFixture::BUILDER_ROOT.'/agy-brain');
            $signal = $this->stackHttpClient()->request('POST', $this->url.'/api/om/v1/observe', [
                'headers' => $headers,
                'json' => [
                    'contract_version' => MemoryObserveRequest::CONTRACT_VERSION,
                    'source_kind' => $source,
                    'session_id' => $sessionId,
                    'end_seq' => ProjectSourceFixture::AGY_SESSION_END_SEQ,
                ],
            ]);
            self::assertSame(202, $signal->getStatusCode());

            // Synthetic committed memory, as with the legacy fixture imported above; no live
            // provider is called by this browser journey. Evidence is read by the real MCP server.
            $connection = self::getContainer()->get('doctrine')->getConnection();
            $agyMemoryId = hash('sha256', 'synthetic agy browser observation');
            $refs = array_map(static fn (int $seq): array => ['run_id' => $sessionId, 'seq' => $seq], range(1, ProjectSourceFixture::AGY_SESSION_END_SEQ));
            $connection->beginTransaction();
            MemoryRevision::bumpForProject($connection, (int) $projectAgy);
            $connection->executeStatement(
                'INSERT INTO om_observations (memory_session_id, observation_id, boundary_key,
                    source_start_seq, source_end_seq, source_refs_json, content, content_hash,
                    relevance, timestamp, token_count, observer_model, observer_schema_version, created_at)
                 SELECT agy.id, ?, original.boundary_key, 1, ?, ?, original.content, original.content_hash,
                    original.relevance, original.timestamp, original.token_count, original.observer_model,
                    original.observer_schema_version, original.created_at
                 FROM om_observations original
                 JOIN om_sessions imported ON imported.id = original.memory_session_id
                 JOIN om_sessions agy ON agy.project_id = ? AND agy.source_kind = ? AND agy.session_id = ?
                 WHERE imported.project_id = ? AND imported.source_kind = ? AND original.observation_id = ?',
                [$agyMemoryId, ProjectSourceFixture::AGY_SESSION_END_SEQ, json_encode($refs, \JSON_THROW_ON_ERROR),
                    (int) $projectAgy, $source, $sessionId, (int) $projectB, MemorySourceKind::Hatfield->value, ProjectSourceFixture::memoryId(MemoryKind::Observation, 2)],
            );
            $connection->commit();
            $this->openProjectDetail($projectAgy);
            $this->waitForProjectHealth(ProjectHealth::Ready);
            $this->waitForCommittedIndex(1);
            $agySearch = $this->payload($agyClient->callTool(MemoryTools::SEARCH, ['query' => 'synthetic']));
            self::assertSame([$agyMemoryId], array_column($agySearch['results'], 'id'));
            $agyRecall = $this->payload($agyClient->callTool(MemoryTools::RECALL, ['id' => $agyMemoryId]));
            self::assertSame($sessionId, $agyRecall['session_id']);
            self::assertSame([1, 2, 3, 4], array_column($agyRecall['events'], 'seq'));
            self::assertSame('synthetic agy question fx-agy', $agyRecall['events'][0]['payload']['text']);
            self::assertSame('2026-11-25T10:00:00.000Z', $agyRecall['events'][0]['created_at']);
            self::assertSame('read_file', $agyRecall['events'][1]['payload']['tool_calls'][0]['name']);
            self::assertArrayNotHasKey('thinking', $agyRecall['events'][1]['payload']);
            self::assertSame('synthetic agy tool result fx-agy', $agyRecall['events'][2]['payload']['content']);
            $projection = $this->stackHttpClient()->request('GET', $this->url.'/api/om/v1/sessions/'.$source.'/'.$sessionId.'/projection', ['headers' => $headers]);
            self::assertSame(200, $projection->getStatusCode());
            self::assertStringContainsString('synthetic observation mcp-b-2', $projection->toArray()['text']);
            $deleted = $this->stackHttpClient()->request('DELETE', $this->url.'/api/om/v1/sessions/'.$source.'/'.$sessionId, ['headers' => $headers]);
            self::assertSame(200, $deleted->getStatusCode());
            self::assertTrue($deleted->toArray()['deleted']);
            ProjectSourceFixture::assertUnchanged($beforeAgy, ProjectSourceFixture::hashTree(ProjectSourceFixture::BUILDER_ROOT.'/agy-brain'), 'AGY');
        } finally {
            $agyClient?->disconnect();
            $second?->disconnect();
            $first->disconnect();
            if (null !== $projectAgy) {
                $this->deleteRecord('/admin/projects/'.$projectAgy);
            }
            ProjectSourceFixture::assertUnchanged($beforeAgyProject, ProjectSourceFixture::hashTree(ProjectSourceFixture::builderProjectPath('agy-only')), 'AGY-only project');
            if (null !== $projectB) {
                $this->deleteRecord('/admin/projects/'.$projectB);
            }
            if (null !== $projectA) {
                $this->deleteRecord('/admin/projects/'.$projectA);
            }
            ProjectSourceFixture::assertUnchanged($beforeA, ProjectSourceFixture::hashTree(ProjectSourceFixture::builderProjectPath('mcp-a')), 'MCP alpha');
            ProjectSourceFixture::assertUnchanged($beforeB, ProjectSourceFixture::hashTree(ProjectSourceFixture::builderProjectPath('mcp-b')), 'MCP beta');
        }
    }

    private function client(?string $token, string $slug): Client
    {
        $client = Client::builder()
            ->setClientInfo('librarian-browser-journey', '1.0')
            ->setProtocolVersion(ProtocolVersion::V2026_07_28)
            ->setFallbackProtocolVersion(null)
            ->setMaxRetries(0)
            ->build();
        $headers = [
            MemoryContextResolver::PROJECT_HEADER => ProjectSourceFixture::visibleProjectPath($slug),
        ];
        if (null !== $token) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        $client->connect(new HttpTransport($this->url.'/_mcp', $headers, httpClient: new Psr18Client($this->stackHttpClient())));

        return $client;
    }

    /** @return array<string, mixed> */
    private function payload(CallToolResult $result): array
    {
        self::assertFalse($result->isError, json_encode($result->structuredContent, \JSON_THROW_ON_ERROR));
        self::assertIsArray($result->structuredContent);

        return $result->structuredContent;
    }
}
