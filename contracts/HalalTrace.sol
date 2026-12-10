// SPDX-License-Identifier: MIT
pragma solidity ^0.8.24;

import {AccessControl} from "@openzeppelin/contracts@5.1.0/access/AccessControl.sol";

/// @title HalalTrace PK
/// @notice Tracks halal meat in Pakistan from slaughterhouse to shop.
///         - Only registered halal certifiers can approve a batch.
///         - A processor can never output more meat than it received (stops mixing in other meat).
///         - Cold-chain temperature records from registered sensors are stored as hashes.
///         - Anyone can check if a batch is safe to sell.
contract HalalTrace is AccessControl {
    // ---------------------------------------------------------------
    // Roles (who is allowed to do what)
    // ---------------------------------------------------------------
    bytes32 public constant CERTIFIER_ROLE = keccak256("CERTIFIER_ROLE");
    bytes32 public constant SLAUGHTERHOUSE_ROLE = keccak256("SLAUGHTERHOUSE_ROLE");
    bytes32 public constant PROCESSOR_ROLE = keccak256("PROCESSOR_ROLE");
    bytes32 public constant DISTRIBUTOR_ROLE = keccak256("DISTRIBUTOR_ROLE");
    bytes32 public constant RETAILER_ROLE = keccak256("RETAILER_ROLE");
    bytes32 public constant GATEWAY_ROLE = keccak256("GATEWAY_ROLE");

    /// @notice Chilled meat must stay at or below 4.0 °C. Stored as tenths of a degree.
    int16 public constant MAX_TEMP_X10 = 40;

    enum Status {
        Slaughtered, // 0: animal slaughtered, batch created
        Certified, // 1: approved as halal by a certifier
        Processed, // 2: cut and packed from a certified batch
        InTransit, // 3: with a distributor (cold truck)
        AtRetail, // 4: at the shop
        Rejected // 5: certifier said NOT halal
    }

    struct Batch {
        uint256 id;
        uint256 parentId; // 0 = original batch, otherwise the batch it was cut from
        string product; // e.g. "Beef" or "Mutton"
        string origin; // e.g. "Landhi Slaughterhouse, Karachi"
        uint256 weightGrams; // weight of this batch
        uint256 usedGrams; // weight already packed into child batches
        address holder; // who has the batch right now
        Status status;
        address certifier; // who certified it (0 if not yet)
        bytes32 certificateHash; // hash of the certificate PDF kept off-chain
        uint256 tempViolations; // number of cold-chain breaks
        uint64 createdAt;
    }

    struct Step {
        Status status;
        address actor;
        uint64 time;
        string note;
    }

    struct TempWindow {
        bytes32 dataHash; // keccak256 of the raw readings file
        address sensor;
        int16 minTempX10;
        int16 maxTempX10;
        uint64 time;
        bool violation;
    }

    uint256 public batchCount;
    mapping(uint256 => Batch) private batches;
    mapping(uint256 => Step[]) private history;
    mapping(uint256 => TempWindow[]) private tempWindows;

    /// @notice Licence end date for each certifier (set by the admin, e.g. Pakistan Halal Authority).
    mapping(address => uint64) public certifierValidUntil;
    /// @notice A certifier caught issuing fake certificates is revoked; all its batches become unsafe.
    mapping(address => bool) public certifierRevoked;
    /// @notice Temperature sensors that are allowed to send readings.
    mapping(address => bool) public isSensor;

    // ---------------------------------------------------------------
    // Events
    // ---------------------------------------------------------------
    event CertifierAdded(address indexed certifier, uint64 validUntil);
    event CertifierRevoked(address indexed certifier);
    event SensorAdded(address indexed sensor);
    event BatchCreated(uint256 indexed id, uint256 indexed parentId, address indexed by, uint256 weightGrams);
    event StatusChanged(uint256 indexed id, Status status, address indexed by, string note);
    event TempRecorded(uint256 indexed id, bytes32 dataHash, int16 maxTempX10, bool violation);

    // ---------------------------------------------------------------
    // Errors
    // ---------------------------------------------------------------
    error BatchNotFound(uint256 id);
    error WrongStatus(uint256 id, Status current);
    error NotHolder(uint256 id, address caller);
    error CertifierNotValid(address certifier);
    error NotEnoughMeat(uint256 id, uint256 available, uint256 requested);
    error ZeroWeight();
    error ReceiverMissingRole(address receiver);
    error UnknownSensor(address sensor);

    constructor(address admin) {
        _grantRole(DEFAULT_ADMIN_ROLE, admin);
    }

    // ---------------------------------------------------------------
    // Admin (regulator) functions
    // ---------------------------------------------------------------

    /// @notice Register a halal certification body until a given date.
    function addCertifier(address certifier, uint64 validUntil) external onlyRole(DEFAULT_ADMIN_ROLE) {
        certifierValidUntil[certifier] = validUntil;
        certifierRevoked[certifier] = false;
        _grantRole(CERTIFIER_ROLE, certifier);
        emit CertifierAdded(certifier, validUntil);
    }

    /// @notice Remove a certifier. Every batch it certified will show as not safe.
    function revokeCertifier(address certifier) external onlyRole(DEFAULT_ADMIN_ROLE) {
        certifierRevoked[certifier] = true;
        certifierValidUntil[certifier] = 0;
        _revokeRole(CERTIFIER_ROLE, certifier);
        emit CertifierRevoked(certifier);
    }

    /// @notice Register a temperature sensor.
    function addSensor(address sensor) external onlyRole(DEFAULT_ADMIN_ROLE) {
        isSensor[sensor] = true;
        emit SensorAdded(sensor);
    }

    // ---------------------------------------------------------------
    // Supply chain steps
    // ---------------------------------------------------------------

    /// @notice Step 1: the slaughterhouse records a new batch of meat.
    function createBatch(string calldata product, string calldata origin, uint256 weightGrams)
        external
        onlyRole(SLAUGHTERHOUSE_ROLE)
        returns (uint256 id)
    {
        if (weightGrams == 0) revert ZeroWeight();
        id = _newBatch(0, product, origin, weightGrams, Status.Slaughtered);
        _addStep(id, Status.Slaughtered, "Slaughtered and recorded");
    }

    /// @notice Step 2: a certifier approves the batch as halal.
    /// @param certificateHash keccak256 hash of the certificate PDF (the file stays off-chain).
    function certifyBatch(uint256 id, bytes32 certificateHash) external onlyRole(CERTIFIER_ROLE) {
        Batch storage b = _get(id);
        if (b.status != Status.Slaughtered) revert WrongStatus(id, b.status);
        if (!_certifierValid(msg.sender)) revert CertifierNotValid(msg.sender);

        b.status = Status.Certified;
        b.certifier = msg.sender;
        b.certificateHash = certificateHash;
        _addStep(id, Status.Certified, "Certified halal");
    }

    /// @notice Step 2 (other outcome): a certifier rejects the batch.
    function rejectBatch(uint256 id, string calldata reason) external onlyRole(CERTIFIER_ROLE) {
        Batch storage b = _get(id);
        if (b.status != Status.Slaughtered) revert WrongStatus(id, b.status);
        if (!_certifierValid(msg.sender)) revert CertifierNotValid(msg.sender);

        b.status = Status.Rejected;
        b.certifier = msg.sender;
        _addStep(id, Status.Rejected, reason);
    }

    /// @notice Hand a batch to the next party (for example slaughterhouse -> processor).
    function transferBatch(uint256 id, address to) external {
        Batch storage b = _get(id);
        if (b.holder != msg.sender) revert NotHolder(id, msg.sender);
        if (b.status == Status.Rejected) revert WrongStatus(id, b.status);
        if (!_inSupplyChain(to)) revert ReceiverMissingRole(to);
        b.holder = to;
        _addStep(id, b.status, "Handed over to next party");
    }

    /// @notice Step 3: a processor cuts a certified batch into a smaller pack batch.
    ///         Mass balance: total packed weight can never be more than the original weight.
    function processBatch(uint256 parentId, uint256 outGrams, string calldata note)
        external
        onlyRole(PROCESSOR_ROLE)
        returns (uint256 childId)
    {
        Batch storage p = _get(parentId);
        if (p.holder != msg.sender) revert NotHolder(parentId, msg.sender);
        if (p.status != Status.Certified) revert WrongStatus(parentId, p.status);
        if (outGrams == 0) revert ZeroWeight();
        uint256 available = p.weightGrams - p.usedGrams;
        if (outGrams > available) revert NotEnoughMeat(parentId, available, outGrams);

        p.usedGrams += outGrams;
        childId = _newBatch(parentId, p.product, p.origin, outGrams, Status.Processed);
        Batch storage c = batches[childId];
        c.certifier = p.certifier;
        c.certificateHash = p.certificateHash;
        _addStep(childId, Status.Processed, note);
    }

    /// @notice Step 4: the processor sends packs to a distributor.
    function shipBatch(uint256 id, address distributor) external {
        Batch storage b = _get(id);
        if (b.holder != msg.sender) revert NotHolder(id, msg.sender);
        if (b.status != Status.Processed) revert WrongStatus(id, b.status);
        if (!hasRole(DISTRIBUTOR_ROLE, distributor)) revert ReceiverMissingRole(distributor);
        b.holder = distributor;
        b.status = Status.InTransit;
        _addStep(id, Status.InTransit, "Shipped in cold truck");
    }

    /// @notice Step 5: the distributor delivers packs to a shop.
    function deliverBatch(uint256 id, address retailer) external {
        Batch storage b = _get(id);
        if (b.holder != msg.sender) revert NotHolder(id, msg.sender);
        if (b.status != Status.InTransit) revert WrongStatus(id, b.status);
        if (!hasRole(RETAILER_ROLE, retailer)) revert ReceiverMissingRole(retailer);
        b.holder = retailer;
        b.status = Status.AtRetail;
        _addStep(id, Status.AtRetail, "Delivered to shop");
    }

    // ---------------------------------------------------------------
    // Cold chain (simulated IoT sensor through the gateway)
    // ---------------------------------------------------------------

    /// @notice The gateway saves a summary of a time window of sensor readings.
    ///         The raw readings stay in a file; only their hash is stored here,
    ///         so any later change to the file can be detected.
    function recordTemperature(
        uint256 id,
        address sensor,
        bytes32 dataHash,
        int16 minTempX10,
        int16 maxTempX10
    ) external onlyRole(GATEWAY_ROLE) {
        Batch storage b = _get(id);
        if (!isSensor[sensor]) revert UnknownSensor(sensor);
        if (b.status == Status.Rejected) revert WrongStatus(id, b.status);

        bool violation = maxTempX10 > MAX_TEMP_X10;
        tempWindows[id].push(TempWindow(dataHash, sensor, minTempX10, maxTempX10, uint64(block.timestamp), violation));
        if (violation) {
            b.tempViolations += 1;
            _addStep(id, b.status, "Cold chain broken: temperature above 4.0 C");
        }
        emit TempRecorded(id, dataHash, maxTempX10, violation);
    }

    // ---------------------------------------------------------------
    // Read functions (used by the QR page)
    // ---------------------------------------------------------------

    /// @notice True only if: certified, not rejected, certifier not revoked, no cold-chain breaks.
    function isSafeToSell(uint256 id) public view returns (bool) {
        Batch storage b = _get(id);
        if (b.status == Status.Rejected || b.status == Status.Slaughtered) return false;
        if (b.certifier == address(0) || certifierRevoked[b.certifier]) return false;
        if (b.tempViolations > 0) return false;
        // a pack is also unsafe if the batch it was cut from had a cold-chain break
        if (b.parentId != 0 && batches[b.parentId].tempViolations > 0) return false;
        return true;
    }

    function getBatch(uint256 id) external view returns (Batch memory) {
        return _get(id);
    }

    function getHistory(uint256 id) external view returns (Step[] memory) {
        _get(id);
        return history[id];
    }

    function getTempWindows(uint256 id) external view returns (TempWindow[] memory) {
        _get(id);
        return tempWindows[id];
    }

    // ---------------------------------------------------------------
    // Internal helpers
    // ---------------------------------------------------------------

    function _newBatch(uint256 parentId, string memory product, string memory origin, uint256 weightGrams, Status s)
        internal
        returns (uint256 id)
    {
        id = ++batchCount;
        Batch storage b = batches[id];
        b.id = id;
        b.parentId = parentId;
        b.product = product;
        b.origin = origin;
        b.weightGrams = weightGrams;
        b.holder = msg.sender;
        b.status = s;
        b.createdAt = uint64(block.timestamp);
        emit BatchCreated(id, parentId, msg.sender, weightGrams);
    }

    function _addStep(uint256 id, Status s, string memory note) internal {
        history[id].push(Step(s, msg.sender, uint64(block.timestamp), note));
        emit StatusChanged(id, s, msg.sender, note);
    }

    function _get(uint256 id) internal view returns (Batch storage b) {
        b = batches[id];
        if (b.id == 0) revert BatchNotFound(id);
    }

    function _certifierValid(address c) internal view returns (bool) {
        return !certifierRevoked[c] && certifierValidUntil[c] >= block.timestamp;
    }

    function _inSupplyChain(address a) internal view returns (bool) {
        return hasRole(SLAUGHTERHOUSE_ROLE, a) || hasRole(PROCESSOR_ROLE, a) || hasRole(DISTRIBUTOR_ROLE, a)
            || hasRole(RETAILER_ROLE, a);
    }
}
