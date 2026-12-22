<?php

/*
 *
 *     _             _
 *    / \   _ __ ___ | |__   ___ _ __
 *   / _ \ | '_ ` _ \| '_ \ / _ \ '__|
 *  / ___ \| | | | | | |_) |  __/ |
 * /_/   \_\_| |_| |_|_.__/ \___|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author AmberPM Team
 * @link https://github.com/Amber-PM/Amber
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\network\mcpe\handler;

use pocketmine\lang\KnownTranslationFactory;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\ResourcePackChunkDataPacket;
use pocketmine\network\mcpe\protocol\ResourcePackChunkRequestPacket;
use pocketmine\network\mcpe\protocol\ResourcePackClientResponsePacket;
use pocketmine\network\mcpe\protocol\ResourcePackDataInfoPacket;
use pocketmine\network\mcpe\protocol\ResourcePacksInfoPacket;
use pocketmine\network\mcpe\protocol\ResourcePackStackPacket;
use pocketmine\network\mcpe\protocol\types\Experiments;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackInfoEntry;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackStackEntry;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackType;
use pocketmine\network\PacketHandlingException;
use pocketmine\resourcepacks\ResourcePack;
use Ramsey\Uuid\Uuid;
use function array_keys;
use function array_map;
use function ceil;
use function count;
use function implode;
use function sprintf;
use function strpos;
use function strtolower;
use function substr;

/**
 * Handler used for the resource packs sequence phase of the session. This handler takes care of downloading resource
 * packs to the client.
 */
class ResourcePacksPacketHandler extends PacketHandler{
	private const PACK_CHUNK_SIZE = 256 * 1024; //256KB

	// too many chunks can stall client acks
	private const MAX_CONCURRENT_CHUNK_REQUESTS = 1;

	/**
	 * All data/resource_packs/chemistry* packs need to be listed here to get chemistry blocks to render
	 * correctly, unfortunately there doesn't seem to be a better way to do this
	 */
	private const CHEMISTRY_RESOURCE_PACKS = [
		["b41c2785-c512-4a49-af56-3a87afd47c57", "1.21.30"],
		["a4df0cb3-17be-4163-88d7-fcf7002b935d", "1.21.20"],
		["d19adffe-a2e1-4b02-8436-ca4583368c89", "1.21.10"],
		["85d5603d-2824-4b21-8044-34f441f4fce1", "1.21.0"],
		["e977cd13-0a11-4618-96fb-03dfe9c43608", "1.20.60"],
		["0674721c-a0aa-41a1-9ba8-1ed33ea3e7ed", "1.20.50"],
		["0fba4063-dba1-4281-9b89-ff9390653530", "1.0.0"],
	];

	/**
	 * @var ResourcePack[]
	 * @phpstan-var array<string, ResourcePack>
	 */
	private array $resourcePacksById = [];

	private bool $requestedMetadata = false;
	private bool $requestedStack = false;

	/** @var bool[][] */
	private array $downloadedChunks = [];

	/** @phpstan-var \SplQueue<array{ResourcePack, int}> */
	private \SplQueue $requestQueue;

	private int $activeRequests = 0;
	// vanilla may pipeline a whole pack
	// queue indices and read chunk bytes on dispatch
	private const MAX_LOCAL_QUEUED_REQUESTS = 64;
	private const MAX_LOCAL_PUMP_OPERATIONS = 16;
	private const MAX_LOCAL_TOTAL_REQUESTS = 4096;
	private bool $localCompletion;
	private const LOCAL_IDLE_TIMEOUT = 120.0;
	private const LOCAL_ABSOLUTE_TIMEOUT = 1800.0;
	private float $localDeadline;
	private float $localAbsoluteDeadline;
	private bool $localStopped = false;
	private bool $localPumping = false;
	private int $localTotalRequests = 0;
	/** @var array<string, int> */
	private array $localExpectedChunks = [];
	/** @var array<string, int> */
	private array $localSubmittedChunks = [];

	/**
	 * @param ResourcePack[] $resourcePackStack
	 * @param string[]       $encryptionKeys
	 * @param string[]       $cdnUrls
	 *
	 * @phpstan-param list<ResourcePack>    $resourcePackStack
	 * @phpstan-param array<string, string> $encryptionKeys
	 * @phpstan-param \Closure() : void     $completionCallback
	 * @phpstan-param array<string, string> $cdnUrls
	 */
	public function __construct(
		protected NetworkSession $session,
		private array $resourcePackStack,
		private array $encryptionKeys,
		private bool $mustAccept,
		private bool $forceDisableVibrantVisuals,
		private bool $educationContentEnabled,
		private \Closure $completionCallback,
		private array $cdnUrls = []
	){
		$this->localCompletion = $session->usesLocalResourcePackSendCompletion();
		$now = hrtime(true) / 1_000_000_000;
		$this->localDeadline = $now + (count($cdnUrls) > 0 ? self::LOCAL_ABSOLUTE_TIMEOUT : self::LOCAL_IDLE_TIMEOUT);
		$this->localAbsoluteDeadline = $now + self::LOCAL_ABSOLUTE_TIMEOUT;
		$this->requestQueue = new \SplQueue();
		foreach($resourcePackStack as $pack){
			$this->resourcePacksById[$pack->getPackId()] = $pack;
		}
	}

	private function getPackById(string $id) : ?ResourcePack{
		return $this->resourcePacksById[strtolower($id)] ?? null;
	}

	public function setUp() : void{
		$resourcePackEntries = array_map(function(ResourcePack $pack) : ResourcePackInfoEntry{
			//TODO: more stuff

			return new ResourcePackInfoEntry(
				Uuid::fromString($pack->getPackId()),
				$pack->getPackVersion(),
				$pack->getPackSize(),
				$this->encryptionKeys[$pack->getPackId()] ?? "",
				"",
				$pack->getPackId(),
				false,
				cdnUrl: $this->cdnUrls[$pack->getPackId()] ?? ""
			);
		}, $this->resourcePackStack);
		$legacyCdnUrls = [];
		foreach($this->resourcePackStack as $pack){
			if(isset($this->cdnUrls[$pack->getPackId()])){
				$legacyCdnUrls[$pack->getPackId() . "_" . $pack->getPackVersion()] = $this->cdnUrls[$pack->getPackId()];
			}
		}
		//TODO: support forcing server packs
		$this->session->sendDataPacket(ResourcePacksInfoPacket::create(
			resourcePackEntries: $resourcePackEntries,
			behaviorPackEntries: [],
			mustAccept: $this->mustAccept,
			hasAddons: false,
			hasScripts: false,
			forceServerPacks: false,
			cdnUrls: $legacyCdnUrls,
			worldTemplateId: Uuid::fromString(Uuid::NIL),
			worldTemplateVersion: "",
			forceDisableVibrantVisuals: $this->forceDisableVibrantVisuals,
		));
		$this->session->getLogger()->debug("Waiting for client to accept resource packs");
	}

	private function disconnectWithError(string $error) : void{
		$this->cancelPendingLocalTransfers();
		$this->session->disconnectWithError(
			reason: "Error downloading resource packs: " . $error,
			disconnectScreenMessage: KnownTranslationFactory::disconnectionScreen_resourcePack()
		);
	}

	public function handleResourcePackClientResponse(ResourcePackClientResponsePacket $packet) : bool{
		if($this->localCompletion && $this->localStopped){ return false; }
		switch($packet->status){
			case ResourcePackClientResponsePacket::STATUS_REFUSED:
				//TODO: add lang strings for this
				$this->session->disconnect("Refused resource packs", "You must accept resource packs to join this server.", true);
				break;
			case ResourcePackClientResponsePacket::STATUS_SEND_PACKS:
				if($this->requestedMetadata){
					throw new PacketHandlingException("Cannot request resource pack metadata multiple times");
				}
				$this->requestedMetadata = true;

				if($this->requestedStack){
					//client already told us that they have all the packs, they shouldn't be asking for more
					throw new PacketHandlingException("Cannot request resource pack metadata after resource pack stack");
				}

				if(count($packet->packIds) > count($this->resourcePacksById)){
					throw new PacketHandlingException(sprintf("Requested metadata for more resource packs (%d) than available on the server (%d)", count($packet->packIds), count($this->resourcePacksById)));
				}

				$seen = [];
				foreach($packet->packIds as $uuid){
					//dirty hack for mojang's dirty hack for versions
					$splitPos = strpos($uuid, "_");
					if($splitPos !== false){
						$uuid = substr($uuid, 0, $splitPos);
					}
					$pack = $this->getPackById($uuid);

					if(!($pack instanceof ResourcePack)){
						//Client requested a resource pack but we don't have it available on the server
						$this->disconnectWithError("Unknown pack $uuid requested, available packs: " . implode(", ", array_keys($this->resourcePacksById)));
						return false;
					}
					if(isset($seen[$pack->getPackId()])){
						throw new PacketHandlingException("Repeated metadata request for pack $uuid");
					}

					$this->session->sendDataPacket(ResourcePackDataInfoPacket::create(
						$pack->getPackId(),
						self::PACK_CHUNK_SIZE,
						(int) ceil($pack->getPackSize() / self::PACK_CHUNK_SIZE),
						$pack->getPackSize(),
						$pack->getSha256(),
						false,
						ResourcePackType::RESOURCES
					));
					$seen[$pack->getPackId()] = true;
					if($this->localCompletion){
						$this->localExpectedChunks[$pack->getPackId()] = (int) ceil($pack->getPackSize() / self::PACK_CHUNK_SIZE);
					}
				}
				$this->recordLocalProgress();
				$this->session->getLogger()->debug("Player requested download of " . count($packet->packIds) . " resource packs");
				break;
			case ResourcePackClientResponsePacket::STATUS_HAVE_ALL_PACKS:
				if($this->localCompletion){
					if($this->activeRequests !== 0 || !$this->requestQueue->isEmpty()){
						throw new PacketHandlingException("Resource pack download response before local chunk submission completed");
					}
					foreach($this->localExpectedChunks as $id => $expected){
						if(($this->localSubmittedChunks[$id] ?? 0) !== $expected){
							throw new PacketHandlingException("Resource pack download response before all requested chunks were submitted");
						}
					}
				}
				if($this->requestedStack){
					throw new PacketHandlingException("Cannot request resource pack stack multiple times");
				}
				$this->requestedStack = true;

				$stack = array_map(static function(ResourcePack $pack) : ResourcePackStackEntry{
					return new ResourcePackStackEntry($pack->getPackId(), $pack->getPackVersion(), ""); //TODO: subpacks
				}, $this->resourcePackStack);

				if($this->educationContentEnabled){
					//chemistry resources are still separate from vanilla in 1.26.x clients.
					if($this->session->getProtocolId() >= ProtocolInfo::PROTOCOL_1_26_40){
						$stack[] = new ResourcePackStackEntry("d34cfa4b-2ad1-453d-a0db-668b429a3ea0", "1.26.40", "");
					}
					foreach(self::CHEMISTRY_RESOURCE_PACKS as [$uuid, $version]){
						$stack[] = new ResourcePackStackEntry($uuid, $version, "");
					}
				}

				$this->session->sendDataPacket(ResourcePackStackPacket::create($stack, [], false, "*", new Experiments([], false), false));
				$this->recordLocalProgress();
				$this->session->getLogger()->debug("Applying resource pack stack");
				break;
			case ResourcePackClientResponsePacket::STATUS_COMPLETED:
				if($this->localCompletion){
					if(!$this->requestedStack){ throw new PacketHandlingException("Resource pack completion before stack response"); }
					$this->cancelPendingLocalTransfers();
				}
				$this->session->getLogger()->debug("Resource packs sequence completed");
				if($this->session->getHandler() === $this){
					$this->session->setHandler(null); //a repeated completion must not create the player twice
				}
				($this->completionCallback)();
				break;
			default:
				return false;
		}

		return true;
	}

	public function handleResourcePackChunkRequest(ResourcePackChunkRequestPacket $packet) : bool{
		if($this->localCompletion){
			if($this->localStopped || !$this->session->isConnected()){ return false; }
			if(!$this->requestedMetadata || $this->requestedStack){
				throw new PacketHandlingException("Resource pack chunk request outside download stage");
			}
			if($this->requestQueue->count() >= self::MAX_LOCAL_QUEUED_REQUESTS || $this->localTotalRequests >= self::MAX_LOCAL_TOTAL_REQUESTS){
				$this->disconnectWithError("Resource pack request limit exceeded");
				return false;
			}
			if(!isset($this->localExpectedChunks[strtolower($packet->packId)])){
				throw new PacketHandlingException("Chunk requested for a pack without requested metadata");
			}
		}
		$pack = $this->getPackById($packet->packId);
		if(!($pack instanceof ResourcePack)){
			$this->disconnectWithError("Invalid request for chunk $packet->chunkIndex of unknown pack $packet->packId, available packs: " . implode(", ", array_keys($this->resourcePacksById)));
			return false;
		}

		$packId = $pack->getPackId(); //use this because case may be different

		if(isset($this->downloadedChunks[$packId][$packet->chunkIndex])){
			$this->disconnectWithError("Duplicate request for chunk $packet->chunkIndex of pack $packet->packId");
			return false;
		}

		$offset = $packet->chunkIndex * self::PACK_CHUNK_SIZE;
		if($offset < 0 || $offset >= $pack->getPackSize()){
			$this->disconnectWithError("Invalid out-of-bounds request for chunk $packet->chunkIndex of $packet->packId: offset $offset, file size " . $pack->getPackSize());
			return false;
		}

		if(!isset($this->downloadedChunks[$packId])){
			$this->downloadedChunks[$packId] = [$packet->chunkIndex => true];
		}else{
			$this->downloadedChunks[$packId][$packet->chunkIndex] = true;
		}

		$this->requestQueue->enqueue([$pack, $packet->chunkIndex]);
		if($this->localCompletion){ ++$this->localTotalRequests; }
		$this->processChunkRequestQueue();

		return true;
	}

	private function processChunkRequestQueue() : void{
		if($this->localCompletion){
			$this->processLocalChunkRequestQueue();
			return;
		}
		if($this->activeRequests >= self::MAX_CONCURRENT_CHUNK_REQUESTS || $this->requestQueue->isEmpty()){
			return;
		}
		/**
		 * @var ResourcePack $pack
		 * @var int          $chunkIndex
		 */
		[$pack, $chunkIndex] = $this->requestQueue->dequeue();

		$packId = $pack->getPackId();
		$offset = $chunkIndex * self::PACK_CHUNK_SIZE;
		$chunkData = $pack->getPackChunk($offset, self::PACK_CHUNK_SIZE);
		$this->activeRequests++;
		$this->session
			->sendResourcePackChunk(ResourcePackChunkDataPacket::create($packId, $chunkIndex, $offset, $chunkData))
			->onCompletion(
				function() : void{
					$this->activeRequests--;
					$this->processChunkRequestQueue();
				},
				function() : void{
					// disconnect may already have closed the session
					$this->disconnectWithError("Plugin interrupted sending of resource packs");
				}
			);
	}

	private function processLocalChunkRequestQueue() : void{
		if($this->localPumping || $this->localStopped || !$this->session->isConnected()){ return; }
		$this->localPumping = true;
		try{
			// bound work even when completion reenters
			for($work = 0; $work < self::MAX_LOCAL_PUMP_OPERATIONS && !$this->localStopped && $this->activeRequests < self::MAX_CONCURRENT_CHUNK_REQUESTS && !$this->requestQueue->isEmpty(); ++$work){
				[$pack, $chunkIndex] = $this->requestQueue->dequeue();
				$packId = $pack->getPackId();
				$offset = $chunkIndex * self::PACK_CHUNK_SIZE;
				$this->activeRequests++;
				$reference = \WeakReference::create($this);
				try{
					$promise = $this->session->sendResourcePackChunk(ResourcePackChunkDataPacket::create($packId, $chunkIndex, $offset, $pack->getPackChunk($offset, self::PACK_CHUNK_SIZE)));
				}catch(\Throwable){
					$this->disconnectWithError("Failed to prepare resource pack chunk");
					return;
				}
				$promise->onCompletion(
					static function() use ($reference, $packId) : void{
						$handler = $reference->get();
						if($handler === null || $handler->localStopped){ return; }
						$handler->activeRequests--;
						$handler->localSubmittedChunks[$packId] = ($handler->localSubmittedChunks[$packId] ?? 0) + 1;
						$handler->recordLocalProgress();
						$handler->processChunkRequestQueue();
					},
					static function() use ($reference) : void{
						$handler = $reference->get();
						if($handler !== null && !$handler->localStopped){ $handler->disconnectWithError("Local reliable resource pack send failed or timed out"); }
					}
				);
			}
		}finally{
			$this->localPumping = false;
		}
	}

	// stop before cancellation callbacks can reenter
	public function cancelPendingLocalTransfers() : void{
		if(!$this->localCompletion){ return; }
		$this->localStopped = true;
		$this->activeRequests = 0;
		$this->requestQueue = new \SplQueue();
		$this->downloadedChunks = [];
		$this->localExpectedChunks = $this->localSubmittedChunks = [];
	}

	private function recordLocalProgress() : void{
		if($this->localCompletion && !$this->localStopped){
			$this->localDeadline = hrtime(true) / 1_000_000_000 + self::LOCAL_IDLE_TIMEOUT;
		}
	}

	public function checkLocalTimeout(float $now) : void{
		if($this->localCompletion && !$this->localStopped && ($now >= $this->localDeadline || $now >= $this->localAbsoluteDeadline)){
			$this->disconnectWithError("Resource pack negotiation timed out");
		}
	}
}
