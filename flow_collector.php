#!/usr/bin/env php
<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
} else {
	declare(ticks = 100);
}

ini_set('output_buffering', 'Off');
ini_set('max_runtime', '-1');
ini_set('memory_limit', '1024M');

set_time_limit(0);
ob_implicit_flush();

chdir(__DIR__ . '/../../');
require('./include/cli_check.php');

global $config;
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/plugins/flowview/setup.php');
require_once($config['base_path'] . '/plugins/flowview/includes/functions.php');
require_once($config['base_path'] . '/plugins/flowview/includes/flow_templates.php');
require_once($config['base_path'] . '/plugins/flowview/includes/collector_stats.php');
chdir(__DIR__);

ini_set('max_execution_time', '-1');

flowview_connect();

/* include arrays after flowview_connect() */
require_once($config['base_path'] . '/plugins/flowview/includes/arrays.php');

$debug     = false;
$force     = false;
$reload    = true;
$taskname  = '';

$shortopts = 'VvHh';
$longopts = [
	'listener-id::',
	'debug',
	'force',
	'version',
	'help',
];

$options = getopt($shortopts, $longopts);

foreach($options as $arg => $value) {
	switch($arg) {
		case 'listener-id':
			if ($value > 0) {
				$listener_id = $value;
			} else {
				print "FATAL: Option 'listener-id' is not numeric" . PHP_EOL;
				exit(1);
			}

			break;
		case 'debug':
			$debug = true;

			break;
		case 'force':
			$force = true;

			break;
		case 'version':
			display_version();

			break;
		case 'help':
			display_help();

			break;
	}
}

if (empty($listener_id)) {
	print "FATAL: You must provide a --listener-id" . PHP_EOL;
	exit(1);
}

/* install signal handlers for UNIX only, without restarting a blocked read, so an idle collector still stops */
if (function_exists('pcntl_signal')) {
	pcntl_signal(SIGTERM, 'sig_handler', false);
	pcntl_signal(SIGINT, 'sig_handler', false);
	pcntl_signal(SIGHUP, 'sig_handler', false);
}

$templates  = [];
$tlengths   = [];

/** @var array<string, array<int, array{options: bool, flow: bool, app: bool, supported: bool}>> $tmeta */
$tmeta      = [];
$tsupported = [];

/* when each template key last sent a packet, to drop the templates seen longest ago first */
$tseen      = [];

/* the number of fields each template key keeps, as they take the memory of a template */
$tfields    = [];

/* the most templates an exporter domain, and the whole collector, keeps */
const FLOWVIEW_TEMPLATES_PER_KEY = 1024;
const FLOWVIEW_TEMPLATES_TOTAL   = 16384;
const FLOWVIEW_TEMPLATE_FIELDS   = 262144;
$start     = 0;

/* the hours that received flows with an application, to rebuild their NBAR summaries */
$flowview_app_hours = [];

$pacmap = [
	'unsigned8'            => 'C',
	'unsigned16'           => 'n',
	'unsigned32'           => 'N',
	'unsigned64'           => 'J',
	'float64'              => '',
	'boolean'              => '',
	'ipv4Address'          => 'C4',
	'ipv6Address'          => 'n8',
	'octetArray'           => '',
	'string'               => '',
	'macAddress'           => 'C6',
	'dateTimeSeconds'      => '',
	'dateTimeMilliseconds' => 'J',
	'dateTimeMicroseconds' => '',
	'dateTimeNanoseconds'  => '',
	'basicList'            => '',
	'subTemplateList'      => '',
	'subTemplateMultiList' => '',
];

/**
 * The specification for allfields can be found here:
 * - https://www.iana.org/assignments/ipfix/ipfix.xhtml
 *
 * Slight alterations for V9 can be extracted from the Cisco specification here:
 * - https://www.cisco.com/en/US/technologies/tk648/tk362/technologies_white_paper09186a00800a3db9.html
 *
 * Important Note:
 * --------------------------------------------------------------------------------------------------
 * Though the specification says fields like octetDeltaCount are 64bit, it can actually be
 * either 64bit or 32bit depending on the hardware vendors choice with V9.
 * So, as a corrective action, for all numeric types besides float64, we will so a custom mapping
 * when using V9.  See the function flowview_template_unpack() for more details.
 */
$allfields = array(
	1   => ['name' => 'octetDeltaCount',                       'pack' => 'unsigned64'],
	2   => ['name' => 'packetDeltaCount',                      'pack' => 'unsigned64'],
	3   => ['name' => 'deltaFlowCount',                        'pack' => 'unsigned64'],
	4   => ['name' => 'protocolIdentifier',                    'pack' => 'unsigned8'],
	5   => ['name' => 'ipClassOfService',                      'pack' => 'unsigned8'],
	6   => ['name' => 'tcpControlBits',                        'pack' => 'unsigned16'],
	7   => ['name' => 'sourceTransportPort',                   'pack' => 'unsigned16'],
	8   => ['name' => 'sourceIPv4Address',                     'pack' => 'ipv4Address'],
	9   => ['name' => 'sourceIPv4PrefixLength',                'pack' => 'unsigned8'],
	10  => ['name' => 'ingressInterface',                      'pack' => 'unsigned32'],
	11  => ['name' => 'destinationTransportPort',              'pack' => 'unsigned16'],
	12  => ['name' => 'destinationIPv4Address',                'pack' => 'ipv4Address'],
	13  => ['name' => 'destinationIPv4PrefixLength',           'pack' => 'unsigned8'],
	14  => ['name' => 'egressInterface',                       'pack' => 'unsigned32'],
	15  => ['name' => 'ipNextHopIPv4Address',                  'pack' => 'ipv4Address'],
	16  => ['name' => 'bgpSourceAsNumber',                     'pack' => 'unsigned32'],
	17  => ['name' => 'bgpDestinationAsNumber',                'pack' => 'unsigned32'],
	18  => ['name' => 'bgpNexthopIPv4Address',                 'pack' => 'ipv4Address'],
	19  => ['name' => 'postMCastPacketDeltaCount',             'pack' => 'unsigned64'],
	20  => ['name' => 'postMCastOctetDeltaCount',              'pack' => 'unsigned64'],
	21  => ['name' => 'flowEndSysUpTime',                      'pack' => 'unsigned32'],
	22  => ['name' => 'flowStartSysUpTime',                    'pack' => 'unsigned32'],
	23  => ['name' => 'postOctetDeltaCount',                   'pack' => 'unsigned64'],
	24  => ['name' => 'postPacketDeltaCount',                  'pack' => 'unsigned64'],
	25  => ['name' => 'minimumIpTotalLength',                  'pack' => 'unsigned64'],
	26  => ['name' => 'maximumIpTotalLength',                  'pack' => 'unsigned64'],
	27  => ['name' => 'sourceIPv6Address',                     'pack' => 'ipv6Address'],
	28  => ['name' => 'destinationIPv6Address',                'pack' => 'ipv6Address'],
	29  => ['name' => 'sourceIPv6PrefixLength',                'pack' => 'unsigned8'],
	30  => ['name' => 'destinationIPv6PrefixLength',           'pack' => 'unsigned8'],
	31  => ['name' => 'flowLabelIPv6',                         'pack' => 'unsigned32'],
	32  => ['name' => 'icmpTypeCodeIPv4',                      'pack' => 'unsigned16'],
	33  => ['name' => 'igmpType',                              'pack' => 'unsigned8'],
	34  => ['name' => 'samplingInterval',                      'pack' => 'unsigned32'],
	35  => ['name' => 'samplingAlgorithm',                     'pack' => 'unsigned8'],
	36  => ['name' => 'flowActiveTimeout',                     'pack' => 'unsigned16'],
	37  => ['name' => 'flowIdleTimeout',                       'pack' => 'unsigned16'],
	38  => ['name' => 'engineType',                            'pack' => 'unsigned8'],
	39  => ['name' => 'engineId',                              'pack' => 'unsigned8'],
	40  => ['name' => 'exportedOctetTotalCount',               'pack' => 'unsigned64'],
	41  => ['name' => 'exportedMessageTotalCount',             'pack' => 'unsigned64'],
	42  => ['name' => 'exportedFlowRecordTotalCount',          'pack' => 'unsigned64'],
	43  => ['name' => 'ipv4RouterSc',                          'pack' => 'ipv4Address'],
	44  => ['name' => 'sourceIPv4Prefix',                      'pack' => 'ipv4Address'],
	45  => ['name' => 'destinationIPv4Prefix',                 'pack' => 'ipv4Address'],
	46  => ['name' => 'mplsTopLabelType',                      'pack' => 'unsigned8'],
	47  => ['name' => 'mplsTopLabelIPv4Address',               'pack' => 'ipv4Address'],
	48  => ['name' => 'samplerId',                             'pack' => 'unsigned8'],
	49  => ['name' => 'samplerMode',                           'pack' => 'unsigned8'],
	50  => ['name' => 'samplerRandomInterval',                 'pack' => 'unsigned32'],
	51  => ['name' => 'classId',                               'pack' => 'unsigned8'],
	52  => ['name' => 'minimumTTL',                            'pack' => 'unsigned8'],
	53  => ['name' => 'maximumTTL',                            'pack' => 'unsigned8'],
	54  => ['name' => 'fragmentIdentification',                'pack' => 'unsigned32'],
	55  => ['name' => 'postIpClassOfService',                  'pack' => 'unsigned8'],
	56  => ['name' => 'sourceMacAddress',                      'pack' => 'macAddress'],
	57  => ['name' => 'postDestinationMacAddress',             'pack' => 'macAddress'],
	58  => ['name' => 'vlanId',                                'pack' => 'unsigned16'],
	59  => ['name' => 'postVlanId',                            'pack' => 'unsigned16'],
	60  => ['name' => 'ipVersion',                             'pack' => 'unsigned8'],
	61  => ['name' => 'flowDirection',                         'pack' => 'unsigned8'],
	62  => ['name' => 'ipNextHopIPv6Address',                  'pack' => 'ipv6Address'],
	63  => ['name' => 'bgpNexthopIPv6Address',                 'pack' => 'ipv6Address'],
	64  => ['name' => 'ipv6ExtensionHeaders',                  'pack' => 'unsigned32'],

	65  => ['name' => 'vendorReserved',                        'pack' => 'string'],
	66  => ['name' => 'vendorReserved',                        'pack' => 'string'],
	67  => ['name' => 'vendorReserved',                        'pack' => 'string'],
	68  => ['name' => 'vendorReserved',                        'pack' => 'string'],
	69  => ['name' => 'vendorReserved',                        'pack' => 'string'],

	70  => ['name' => 'mplsTopLabelStackSection',              'pack' => 'octetArray'],
	71  => ['name' => 'mplsLabelStackSection2',                'pack' => 'octetArray'],
	72  => ['name' => 'mplsLabelStackSection3',                'pack' => 'octetArray'],
	73  => ['name' => 'mplsLabelStackSection4',                'pack' => 'octetArray'],
	74  => ['name' => 'mplsLabelStackSection5',                'pack' => 'octetArray'],
	75  => ['name' => 'mplsLabelStackSection6',                'pack' => 'octetArray'],
	76  => ['name' => 'mplsLabelStackSection7',                'pack' => 'octetArray'],
	77  => ['name' => 'mplsLabelStackSection8',                'pack' => 'octetArray'],
	78  => ['name' => 'mplsLabelStackSection9',                'pack' => 'octetArray'],
	79  => ['name' => 'mplsLabelStackSection10',               'pack' => 'octetArray'],
	80  => ['name' => 'destinationMacAddress',                 'pack' => 'macAddress'],
	81  => ['name' => 'postSourceMacAddress',                  'pack' => 'macAddress'],
	82  => ['name' => 'interfaceName',                         'pack' => 'string'],
	83  => ['name' => 'interfaceDescription',                  'pack' => 'string'],
	84  => ['name' => 'samplerName',                           'pack' => 'string'],
	85  => ['name' => 'octetTotalCount',                       'pack' => 'unsigned64'],
	86  => ['name' => 'packetTotalCount',                      'pack' => 'unsigned64'],
	87  => ['name' => 'flagsAndSamplerId',                     'pack' => 'unsigned32'],
	88  => ['name' => 'fragmentOffset',                        'pack' => 'unsigned16'],
	89  => ['name' => 'forwardingStatus',                      'pack' => 'unsigned8'],
	90  => ['name' => 'mplsVpnRouteDistinguisher',             'pack' => 'octetArray'],
	91  => ['name' => 'mplsTopLabelPrefixLength',              'pack' => 'unsigned8'],
	92  => ['name' => 'srcTrafficIndex',                       'pack' => 'unsigned32'],
	93  => ['name' => 'dstTrafficIndex',                       'pack' => 'unsigned32'],
	94  => ['name' => 'applicationDescription',                'pack' => 'string'],
	95  => ['name' => 'applicationId',                         'pack' => 'octetArray'],
	96  => ['name' => 'applicationName',                       'pack' => 'string'],
	97  => ['name' => 'Assigned For V9 Compatibility',         'pack' => ''],
	98  => ['name' => 'postIpDiffServCodePoint',               'pack' => 'unsigned8'],
	99  => ['name' => 'multicastReplicationFactor',            'pack' => 'unsigned32'],
	100 => ['name' => 'className',                             'pack' => 'string'],
	101 => ['name' => 'classificationEngineId',                'pack' => 'unsigned8'],
	102 => ['name' => 'layer2packetSectionOffset',             'pack' => 'unsigned16'],
	103 => ['name' => 'layer2packetSectionSize',               'pack' => 'unsigned16'],
	104 => ['name' => 'layer2packetSectionData',               'pack' => 'octetArray'],

	128 => ['name' => 'bgpNextAdjacentAsNumber',               'pack' => 'unsigned32'],
	129 => ['name' => 'bgpPrevAdjacentAsNumber',               'pack' => 'unsigned32'],
	130 => ['name' => 'exporterIPv4Address',                   'pack' => 'ipv4Address'],
	131 => ['name' => 'exporterIPv6Address',                   'pack' => 'ipv6Address'],
	132 => ['name' => 'droppedOctetDeltaCount',                'pack' => 'unsigned64'],
	133 => ['name' => 'droppedPacketDeltaCount',               'pack' => 'unsigned64'],
	134 => ['name' => 'droppedOctetTotalCount',                'pack' => 'unsigned64'],
	135 => ['name' => 'droppedPacketTotalCount',               'pack' => 'unsigned64'],
	136 => ['name' => 'flowEndReason',                         'pack' => 'unsigned8'],
	137 => ['name' => 'commonPropertiesId',                    'pack' => 'unsigned64'],
	138 => ['name' => 'observationPointId',                    'pack' => 'unsigned64'],
	139 => ['name' => 'icmpTypeCodeIPv6',                      'pack' => 'unsigned16'],
	140 => ['name' => 'mplsTopLabelIPv6Address',               'pack' => 'ipv6Address'],
	141 => ['name' => 'lineCardId',                            'pack' => 'unsigned32'],
	142 => ['name' => 'portId',                                'pack' => 'unsigned32'],
	143 => ['name' => 'meteringProcessId',                     'pack' => 'unsigned32'],
	144 => ['name' => 'exportingProcessId',                    'pack' => 'unsigned32'],
	145 => ['name' => 'templateId',                            'pack' => 'unsigned16'],
	146 => ['name' => 'wlanChannelId',                         'pack' => 'unsigned8'],
	147 => ['name' => 'wlanSSID',                              'pack' => 'string'],
	148 => ['name' => 'flowId',                                'pack' => 'unsigned64'],
	149 => ['name' => 'observationDomainId',                   'pack' => 'unsigned32'],
	150 => ['name' => 'flowStartSeconds',                      'pack' => 'dateTimeSeconds'],
	151 => ['name' => 'flowEndSeconds',                        'pack' => 'dateTimeSeconds'],
	152 => ['name' => 'flowStartMilliseconds',                 'pack' => 'dateTimeMilliseconds'],
	153 => ['name' => 'flowEndMilliseconds',                   'pack' => 'dateTimeMilliseconds'],
	154 => ['name' => 'flowStartMicroseconds',                 'pack' => 'dateTimeMicroseconds'],
	155 => ['name' => 'flowEndMicroseconds',                   'pack' => 'dateTimeMicroseconds'],
	156 => ['name' => 'flowStartNanoseconds',                  'pack' => 'dateTimeNanoSeconds'],
	157 => ['name' => 'flowEndNanoseconds',                    'pack' => 'dateTimeNanoSeconds'],
	158 => ['name' => 'flowStartDeltaMicroseconds',            'pack' => 'unsigned32'],
	159 => ['name' => 'flowEndDeltaMicroseconds',              'pack' => 'unsigned32'],
	160 => ['name' => 'systemInitTimeMilliseconds',            'pack' => 'dateTimeMilliseconds'],
	161 => ['name' => 'flowDurationMilliseconds',              'pack' => 'unsigned32'],
	162 => ['name' => 'flowDurationMicroseconds',              'pack' => 'unsigned32'],
	163 => ['name' => 'observedFlowTotalCount',                'pack' => 'unsigned64'],
	164 => ['name' => 'ignoredPacketTotalCount',               'pack' => 'unsigned64'],
	165 => ['name' => 'ignoredOctetTotalCount',                'pack' => 'unsigned64'],
	166 => ['name' => 'notSentFlowTotalCount',                 'pack' => 'unsigned64'],
	167 => ['name' => 'notSentPacketTotalCount',               'pack' => 'unsigned64'],
	168 => ['name' => 'notSentOctetTotalCount',                'pack' => 'unsigned64'],
	169 => ['name' => 'destinationIPv6Prefix',                 'pack' => 'ipv6Address'],
	170 => ['name' => 'sourceIPv6Prefix',                      'pack' => 'ipv6Address'],
	171 => ['name' => 'postOctetTotalCount',                   'pack' => 'unsigned64'],
	172 => ['name' => 'postPacketTotalCount',                  'pack' => 'unsigned64'],
	173 => ['name' => 'flowKeyIndicator',                      'pack' => 'unsigned64'],
	174 => ['name' => 'postMCastPacketTotalCount',             'pack' => 'unsigned64'],
	175 => ['name' => 'postMCastOctetTotalCount',              'pack' => 'unsigned64'],
	176 => ['name' => 'icmpTypeIPv4',                          'pack' => 'unsigned8'],
	177 => ['name' => 'icmpCodeIPv4',                          'pack' => 'unsigned8'],
	178 => ['name' => 'icmpTypeIPv6',                          'pack' => 'unsigned8'],
	179 => ['name' => 'icmpCodeIPv6',                          'pack' => 'unsigned8'],
	180 => ['name' => 'udpSourcePort',                         'pack' => 'unsigned16'],
	181 => ['name' => 'udpDestinationPort',                    'pack' => 'unsigned16'],
	182 => ['name' => 'tcpSourcePort',                         'pack' => 'unsigned16'],
	183 => ['name' => 'tcpDestinationPort',                    'pack' => 'unsigned16'],
	184 => ['name' => 'tcpSequenceNumber',                     'pack' => 'unsigned32'],
	185 => ['name' => 'tcpAcknowledgementNumber',              'pack' => 'unsigned32'],
	186 => ['name' => 'tcpWindowSize',                         'pack' => 'unsigned16'],
	187 => ['name' => 'tcpUrgentPointer',                      'pack' => 'unsigned16'],
	188 => ['name' => 'tcpHeaderLength',                       'pack' => 'unsigned8'],
	189 => ['name' => 'ipHeaderLength',                        'pack' => 'unsigned8'],
	190 => ['name' => 'totalLengthIPv4',                       'pack' => 'unsigned16'],
	191 => ['name' => 'payloadLengthIPv6',                     'pack' => 'unsigned16'],
	192 => ['name' => 'ipTTL',                                 'pack' => 'unsigned8'],
	193 => ['name' => 'nextHeaderIPv6',                        'pack' => 'unsigned8'],
	194 => ['name' => 'mplsPayloadLength',                     'pack' => 'unsigned32'],
	195 => ['name' => 'ipDiffServCodePoint',                   'pack' => 'unsigned8'],
	196 => ['name' => 'ipPrecedence',                          'pack' => 'unsigned8'],
	197 => ['name' => 'fragmentFlags',                         'pack' => 'unsigned8'],
	198 => ['name' => 'octetDeltaSumOfSquares',                'pack' => 'unsigned64'],
	199 => ['name' => 'octetTotalSumOfSquares',                'pack' => 'unsigned64'],
	200 => ['name' => 'mplsTopLabelTTL',                       'pack' => 'unsigned8'],
	201 => ['name' => 'mplsLabelStackLength',                  'pack' => 'unsigned32'],
	202 => ['name' => 'mplsLabelStackDepth',                   'pack' => 'unsigned32'],
	203 => ['name' => 'mplsTopLabelExp',                       'pack' => 'unsigned8'],
	204 => ['name' => 'ipPayloadLength',                       'pack' => 'unsigned32'],
	205 => ['name' => 'udpMessageLength',                      'pack' => 'unsigned16'],
	206 => ['name' => 'isMulticast',                           'pack' => 'unsigned8'],
	207 => ['name' => 'ipv4IHL',                               'pack' => 'unsigned8'],
	208 => ['name' => 'ipv4Options',                           'pack' => 'unsigned32'],
	209 => ['name' => 'tcpOptions',                            'pack' => 'unsigned64'],
	210 => ['name' => 'paddingOctets',                         'pack' => 'octetArray'],
	211 => ['name' => 'collectorIPv4Address',                  'pack' => 'ipv4Address'],
	212 => ['name' => 'collectorIPv6Address',                  'pack' => 'ipv6Address'],
	213 => ['name' => 'exportInterface',                       'pack' => 'unsigned32'],
	214 => ['name' => 'exportProtocolVersion',                 'pack' => 'unsigned8'],
	215 => ['name' => 'exportTransportProtocol',               'pack' => 'unsigned8'],
	216 => ['name' => 'collectorTransportPort',                'pack' => 'unsigned16'],
	217 => ['name' => 'exporterTransportPort',                 'pack' => 'unsigned16'],
	218 => ['name' => 'tcpSynTotalCount',                      'pack' => 'unsigned64'],
	219 => ['name' => 'tcpFinTotalCount',                      'pack' => 'unsigned64'],
	220 => ['name' => 'tcpRstTotalCount',                      'pack' => 'unsigned64'],
	221 => ['name' => 'tcpPshTotalCount',                      'pack' => 'unsigned64'],
	222 => ['name' => 'tcpAckTotalCount',                      'pack' => 'unsigned64'],
	223 => ['name' => 'tcpUrgTotalCount',                      'pack' => 'unsigned64'],
	224 => ['name' => 'ipTotalLength',                         'pack' => 'unsigned64'],
	225 => ['name' => 'postNATSourceIPv4Address',              'pack' => 'ipv4Address'],
	226 => ['name' => 'postNATDestinationIPv4Address',         'pack' => 'ipv4Address'],
	227 => ['name' => 'postNAPTSourceTransportPort',           'pack' => 'unsigned16'],
	228 => ['name' => 'postNAPTDestinationTransportPort',      'pack' => 'unsigned16'],
	229 => ['name' => 'natOriginatingAddressRealm',            'pack' => 'unsigned8'],
	230 => ['name' => 'natEvent',                              'pack' => 'unsigned8'],
	231 => ['name' => 'initiatorOctets',                       'pack' => 'unsigned64'],
	232 => ['name' => 'responderOctets',                       'pack' => 'unsigned64'],
	233 => ['name' => 'firewallEvent',                         'pack' => 'unsigned8'],
	234 => ['name' => 'ingressVRFID',                          'pack' => 'unsigned32'],
	235 => ['name' => 'egressVRFID',                           'pack' => 'unsigned32'],
	236 => ['name' => 'VRFname',                               'pack' => 'string'],
	237 => ['name' => 'postMplsTopLabelExp',                   'pack' => 'unsigned8'],
	238 => ['name' => 'tcpWindowScale',                        'pack' => 'unsigned16'],
	239 => ['name' => 'biflowDirection',                       'pack' => 'unsigned8'],
	240 => ['name' => 'ethernetHeaderLength',                  'pack' => 'unsigned8'],
	241 => ['name' => 'ethernetPayloadLength',                 'pack' => 'unsigned16'],
	242 => ['name' => 'ethernetTotalLength',                   'pack' => 'unsigned16'],
	243 => ['name' => 'dot1qVlanId',                           'pack' => 'unsigned16'],
	244 => ['name' => 'dot1qPriority',                         'pack' => 'unsigned8'],
	245 => ['name' => 'dot1qCustomerVlanId',                   'pack' => 'unsigned16'],
	246 => ['name' => 'dot1qCustomerPriority',                 'pack' => 'unsigned8'],
	247 => ['name' => 'metroEvcId',                            'pack' => 'string'],
	248 => ['name' => 'metroEvcType',                          'pack' => 'unsigned8'],
	249 => ['name' => 'pseudoWireId',                          'pack' => 'unsigned32'],
	250 => ['name' => 'pseudoWireType',                        'pack' => 'unsigned16'],
	251 => ['name' => 'pseudoWireControlWord',                 'pack' => 'unsigned32'],
	252 => ['name' => 'ingressPhysicalInterface',              'pack' => 'unsigned32'],
	253 => ['name' => 'egressPhysicalInterface',               'pack' => 'unsigned32'],
	254 => ['name' => 'postDot1qVlanId',                       'pack' => 'unsigned16'],
	255 => ['name' => 'postDot1qCustomerVlanId',               'pack' => 'unsigned16'],
	256 => ['name' => 'ethernetType',                          'pack' => 'unsigned16'],
	257 => ['name' => 'postIpPrecedence',                      'pack' => 'unsigned8'],
	258 => ['name' => 'collectionTimeMilliseconds',            'pack' => 'dateTimeMilliseconds'],
	259 => ['name' => 'exportSctpStreamId',                    'pack' => 'unsigned16'],
	260 => ['name' => 'maxExportSeconds',                      'pack' => 'dateTimeSeconds'],
	261 => ['name' => 'maxFlowEndSeconds',                     'pack' => 'dateTimeSeconds'],
	262 => ['name' => 'messageMD5Checksum',                    'pack' => 'octetArray'],
	263 => ['name' => 'messageScope',                          'pack' => 'unsigned8'],
	264 => ['name' => 'minExportSeconds',                      'pack' => 'dateTimeSeconds'],
	265 => ['name' => 'minFlowStartSeconds',                   'pack' => 'dateTimeSeconds'],
	266 => ['name' => 'opaqueOctets',                          'pack' => 'octetArray'],
	267 => ['name' => 'sessionScope',                          'pack' => 'unsigned8'],
	268 => ['name' => 'maxFlowEndMicroseconds',                'pack' => 'dateTimeMicroseconds'],
	269 => ['name' => 'maxFlowEndMilliseconds',                'pack' => 'dateTimeMilliseconds'],
	270 => ['name' => 'maxFlowEndNanoseconds',                 'pack' => 'dateTimeNanoseconds'],
	271 => ['name' => 'minFlowStartMicroseconds',              'pack' => 'dateTimeMicroseconds'],
	272 => ['name' => 'minFlowStartMilliseconds',              'pack' => 'dateTimeMilliseconds'],
	273 => ['name' => 'minFlowStartNanoseconds',               'pack' => 'dateTimeNanoseconds'],
	274 => ['name' => 'collectorCertificate',                  'pack' => 'octetArray'],
	275 => ['name' => 'exporterCertificate',                   'pack' => 'octetArray'],
	276 => ['name' => 'dataRecordsReliability',                'pack' => 'boolean'],
	277 => ['name' => 'observationPointType',                  'pack' => 'unsigned8'],
	278 => ['name' => 'newConnectionDeltaCount',               'pack' => 'unsigned32'],
	279 => ['name' => 'connectionSumDurationSeconds',          'pack' => 'unsigned64'],
	280 => ['name' => 'connectionTransactionId',               'pack' => 'unsigned64'],
	281 => ['name' => 'postNATSourceIPv6Address',              'pack' => 'ipv6Address'],
	282 => ['name' => 'postNATDestinationIPv6Address',         'pack' => 'ipv6Address'],
	283 => ['name' => 'natPoolId',                             'pack' => 'unsigned32'],
	284 => ['name' => 'natPoolName',                           'pack' => 'string'],
	285 => ['name' => 'anonymizationFlags',                    'pack' => 'unsigned16'],
	286 => ['name' => 'anonymizationTechnique',                'pack' => 'unsigned16'],
	287 => ['name' => 'informationElementIndex',               'pack' => 'unsigned16'],
	288 => ['name' => 'p2pTechnology',                         'pack' => 'string'],
	289 => ['name' => 'tunnelTechnology',                      'pack' => 'string'],
	290 => ['name' => 'encryptedTechnology',                   'pack' => 'string'],
	291 => ['name' => 'basicList',                             'pack' => 'basicList'],
	292 => ['name' => 'subTemplateList',                       'pack' => 'subTemplateList'],
	293 => ['name' => 'subTemplateMultiList',                  'pack' => 'subTemplateMultiList'],
	294 => ['name' => 'bgpValidityState',                      'pack' => 'unsigned8'],
	295 => ['name' => 'IPSecSPI',                              'pack' => 'unsigned32'],
	296 => ['name' => 'greKey',                                'pack' => 'unsigned32'],
	297 => ['name' => 'natType',                               'pack' => 'unsigned8'],
	298 => ['name' => 'initiatorPackets',                      'pack' => 'unsigned64'],
	299 => ['name' => 'responderPackets',                      'pack' => 'unsigned64'],
	300 => ['name' => 'observationDomainName',                 'pack' => 'string'],
	301 => ['name' => 'selectionSequenceId',                   'pack' => 'unsigned64'],
	302 => ['name' => 'selectorId',                            'pack' => 'unsigned64'],
	303 => ['name' => 'informationElementId',                  'pack' => 'unsigned16'],
	304 => ['name' => 'selectorAlgorithm',                     'pack' => 'unsigned16'],
	305 => ['name' => 'samplingPacketInterval',                'pack' => 'unsigned32'],
	306 => ['name' => 'samplingPacketSpace',                   'pack' => 'unsigned32'],
	307 => ['name' => 'samplingTimeInterval',                  'pack' => 'unsigned32'],
	308 => ['name' => 'samplingTimeSpace',                     'pack' => 'unsigned32'],
	309 => ['name' => 'samplingSize',                          'pack' => 'unsigned32'],
	310 => ['name' => 'samplingPopulation',                    'pack' => 'unsigned32'],
	311 => ['name' => 'samplingProbability',                   'pack' => 'float64'],
	312 => ['name' => 'dataLinkFrameSize',                     'pack' => 'unsigned16'],
	313 => ['name' => 'ipHeaderPacketSection',                 'pack' => 'octetArray'],
	314 => ['name' => 'ipPayloadPacketSection',                'pack' => 'octetArray'],
	315 => ['name' => 'dataLinkFrameSection',                  'pack' => 'octetArray'],
	316 => ['name' => 'mplsLabelStackSection',                 'pack' => 'octetArray'],
	317 => ['name' => 'mplsPayloadPacketSection',              'pack' => 'octetArray'],
	318 => ['name' => 'selectorIdTotalPktsObserved',           'pack' => 'unsigned64'],
	319 => ['name' => 'selectorIdTotalPktsSelected',           'pack' => 'unsigned64'],
	320 => ['name' => 'absoluteError',                         'pack' => 'float64'],
	321 => ['name' => 'relativeError',                         'pack' => 'float64'],
	322 => ['name' => 'observationTimeSeconds',                'pack' => 'dateTimeSeconds'],
	323 => ['name' => 'observationTimeMilliseconds',           'pack' => 'dateTimeMilliseconds'],
	324 => ['name' => 'observationTimeMicroseconds',           'pack' => 'dateTimeMicroseconds'],
	325 => ['name' => 'observationTimeNanoseconds',            'pack' => 'dateTimeNanoseconds'],
	326 => ['name' => 'digestHashValue',                       'pack' => 'unsigned64'],
	327 => ['name' => 'hashIPPayloadOffset',                   'pack' => 'unsigned64'],
	328 => ['name' => 'hashIPPayloadSize',                     'pack' => 'unsigned64'],
	329 => ['name' => 'hashOutputRangeMin',                    'pack' => 'unsigned64'],
	330 => ['name' => 'hashOutputRangeMax',                    'pack' => 'unsigned64'],
	331 => ['name' => 'hashSelectedRangeMin',                  'pack' => 'unsigned64'],
	332 => ['name' => 'hashSelectedRangeMax',                  'pack' => 'unsigned64'],
	333 => ['name' => 'hashDigestOutput',                      'pack' => 'boolean'],
	334 => ['name' => 'hashInitialiserValue',                  'pack' => 'unsigned64'],
	335 => ['name' => 'selectorName',                          'pack' => 'string'],
	336 => ['name' => 'upperCILimit',                          'pack' => 'float64'],
	337 => ['name' => 'lowerCILimit',                          'pack' => 'float64'],
	338 => ['name' => 'confidenceLevel',                       'pack' => 'float64'],
	339 => ['name' => 'informationElementDataType',            'pack' => 'unsigned8'],
	340 => ['name' => 'informationElementDescription',         'pack' => 'string'],
	341 => ['name' => 'informationElementName',                'pack' => 'string'],
	342 => ['name' => 'informationElementRangeBegin',          'pack' => 'unsigned64'],
	343 => ['name' => 'informationElementRangeEnd',            'pack' => 'unsigned64'],
	344 => ['name' => 'informationElementSemantics',           'pack' => 'unsigned8'],
	345 => ['name' => 'informationElementUnits',               'pack' => 'unsigned16'],
	346 => ['name' => 'privateEnterpriseNumber',               'pack' => 'unsigned32'],
	347 => ['name' => 'virtualStationInterfaceId',             'pack' => 'octetArray'],
	348 => ['name' => 'virtualStationInterfaceName',           'pack' => 'string'],
	349 => ['name' => 'virtualStationUUID',                    'pack' => 'octetArray'],
	350 => ['name' => 'virtualStationName',                    'pack' => 'string'],
	351 => ['name' => 'layer2SegmentId',                       'pack' => 'unsigned64'],
	352 => ['name' => 'layer2OctetDeltaCount',                 'pack' => 'unsigned64'],
	353 => ['name' => 'layer2OctetTotalCount',                 'pack' => 'unsigned64'],
	354 => ['name' => 'ingressUnicastPacketTotalCount',        'pack' => 'unsigned64'],
	355 => ['name' => 'ingressMulticastPacketTotalCount',      'pack' => 'unsigned64'],
	356 => ['name' => 'ingressBroadcastPacketTotalCount',      'pack' => 'unsigned64'],
	357 => ['name' => 'egressUnicastPacketTotalCount',         'pack' => 'unsigned64'],
	358 => ['name' => 'egressBroadcastPacketTotalCount',       'pack' => 'unsigned64'],
	359 => ['name' => 'monitoringIntervalStartMilliSeconds',   'pack' => 'dateTimeMilliseconds'],
	360 => ['name' => 'monitoringIntervalEndMilliSeconds',     'pack' => 'dateTimeMilliseconds'],
	361 => ['name' => 'portRangeStart',                        'pack' => 'unsigned16'],
	362 => ['name' => 'portRangeEnd',                          'pack' => 'unsigned16'],
	363 => ['name' => 'portRangeStepSize',                     'pack' => 'unsigned16'],
	364 => ['name' => 'portRangeNumPorts',                     'pack' => 'unsigned16'],
	365 => ['name' => 'staMacAddress',                         'pack' => 'macAddress'],
	366 => ['name' => 'staIPv4Address',                        'pack' => 'ipv4Address'],
	367 => ['name' => 'wtpMacAddress',                         'pack' => 'macAddress'],
	368 => ['name' => 'ingressInterfaceType',                  'pack' => 'unsigned32'],
	369 => ['name' => 'egressInterfaceType',                   'pack' => 'unsigned32'],
	370 => ['name' => 'rtpSequenceNumber',                     'pack' => 'unsigned16'],
	371 => ['name' => 'userName',                              'pack' => 'string'],
	372 => ['name' => 'applicationCategoryName',               'pack' => 'string'],
	373 => ['name' => 'applicationSubCategoryName',            'pack' => 'string'],
	374 => ['name' => 'applicationGroupName',                  'pack' => 'string'],
	375 => ['name' => 'originalFlowsPresent',                  'pack' => 'unsigned64'],
	376 => ['name' => 'originalFlowsInitiated',                'pack' => 'unsigned64'],
	377 => ['name' => 'originalFlowsCompleted',                'pack' => 'unsigned64'],
	378 => ['name' => 'distinctCountOfSourceIPAddress',        'pack' => 'unsigned64'],
	379 => ['name' => 'distinctCountOfDestinationIPAddress',   'pack' => 'unsigned64'],
	380 => ['name' => 'distinctCountOfSourceIPv4Address',      'pack' => 'unsigned32'],
	381 => ['name' => 'distinctCountOfDestinationIPv4Address', 'pack' => 'unsigned32'],
	382 => ['name' => 'distinctCountOfSourceIPv6Address',      'pack' => 'unsigned64'],
	383 => ['name' => 'distinctCountOfDestinationIPv6Address', 'pack' => 'unsigned64'],
	384 => ['name' => 'valueDistributionMethod',               'pack' => 'unsigned8'],
	385 => ['name' => 'rfc3550JitterMilliseconds',             'pack' => 'unsigned32'],
	386 => ['name' => 'rfc3550JitterMicroseconds',             'pack' => 'unsigned32'],
	387 => ['name' => 'rfc3550JitterNanoseconds',              'pack' => 'unsigned32'],
	388 => ['name' => 'dot1qDEI',                              'pack' => 'boolean'],
	389 => ['name' => 'dot1qCustomerDEI',                      'pack' => 'boolean'],
	390 => ['name' => 'flowSelectorAlgorithm',                 'pack' => 'unsigned16'],
	391 => ['name' => 'flowSelectedOctetDeltaCount',           'pack' => 'unsigned64'],
	392 => ['name' => 'flowSelectedPacketDeltaCount',          'pack' => 'unsigned64'],
	393 => ['name' => 'flowSelectedFlowDeltaCount',            'pack' => 'unsigned64'],
	394 => ['name' => 'selectorIDTotalFlowsObserved',          'pack' => 'unsigned64'],
	395 => ['name' => 'selectorIDTotalFlowsSelected',          'pack' => 'unsigned64'],
	396 => ['name' => 'samplingFlowInterval',                  'pack' => 'unsigned64'],
	397 => ['name' => 'samplingFlowSpacing',                   'pack' => 'unsigned64'],
	398 => ['name' => 'flowSamplingTimeInterval',              'pack' => 'unsigned64'],
	399 => ['name' => 'flowSamplingTimeSpacing',               'pack' => 'unsigned64'],
	400 => ['name' => 'hashFlowDomain',                        'pack' => 'unsigned16'],
	401 => ['name' => 'transportOctetDeltaCount',              'pack' => 'unsigned64'],
	402 => ['name' => 'transportPacketDeltaCount',             'pack' => 'unsigned64'],
	403 => ['name' => 'originalExporterIPv4Address',           'pack' => 'ipv4Address'],
	404 => ['name' => 'originalExporterIPv6Address',           'pack' => 'ipv6Address'],
	405 => ['name' => 'originalObservationDomainId',           'pack' => 'unsigned32'],
	406 => ['name' => 'intermediateProcessId',                 'pack' => 'unsigned32'],
	407 => ['name' => 'ignoredDataRecordTotalCount',           'pack' => 'unsigned64'],
	408 => ['name' => 'dataLinkFrameType',                     'pack' => 'unsigned16'],
	409 => ['name' => 'sectionOffset',                         'pack' => 'unsigned16'],
	410 => ['name' => 'sectionExportedOctets',                 'pack' => 'unsigned16'],
	411 => ['name' => 'dot1qServiceInstanceTag',               'pack' => 'octetArray'],
	412 => ['name' => 'dot1qServiceInstanceId',                'pack' => 'unsigned32'],
	413 => ['name' => 'dot1qServiceInstancePriority',          'pack' => 'unsigned8'],
	414 => ['name' => 'dot1qCustomerSourceMacAddress',         'pack' => 'macAddress'],
	415 => ['name' => 'dot1qCustomerDestinationMacAddress',    'pack' => 'macAddress'],
	416 => ['name' => 'deprecated',                            'pack' => 'unsigned64'],
	417 => ['name' => 'postLayer2OctetDeltaCount',             'pack' => 'unsigned64'],
	418 => ['name' => 'postMCastLayer2OctetDeltaCount',        'pack' => 'unsigned64'],
	419 => ['name' => 'deprecated',                            'pack' => 'unsigned64'],
	420 => ['name' => 'postLayer2OctetTotalCount',             'pack' => 'unsigned64'],
	421 => ['name' => 'postMCastLayer2OctetTotalCount',        'pack' => 'unsigned64'],
	422 => ['name' => 'minimumLayer2TotalLength',              'pack' => 'unsigned64'],
	423 => ['name' => 'maximumLayer2TotalLength',              'pack' => 'unsigned64'],
	424 => ['name' => 'droppedLayer2OctetDeltaCount',          'pack' => 'unsigned64'],
	425 => ['name' => 'droppedLayer2OctetTotalCount',          'pack' => 'unsigned64'],
	426 => ['name' => 'ignoredLayer2OctetTotalCount',          'pack' => 'unsigned64'],
	427 => ['name' => 'notSentLayer2OctetTotalCount',          'pack' => 'unsigned64'],
	428 => ['name' => 'layer2OctetDeltaSumOfSquares',          'pack' => 'unsigned64'],
	429 => ['name' => 'layer2OctetTotalSumOfSquares',          'pack' => 'unsigned64'],
	430 => ['name' => 'layer2FrameDeltaCount',                 'pack' => 'unsigned64'],
	431 => ['name' => 'layer2FrameTotalCount',                 'pack' => 'unsigned64'],
	432 => ['name' => 'pseudoWireDestinationIPv4Address',      'pack' => 'ipv4Address'],
	433 => ['name' => 'ignoredLayer2FrameTotalCount',          'pack' => 'unsigned64'],
	434 => ['name' => 'mibObjectValueInteger',                 'pack' => 'signed32'],
	435 => ['name' => 'mibObjectValueOctetString',             'pack' => 'octetArray'],
	436 => ['name' => 'mibObjectValueOID',                     'pack' => 'octetArray'],
	437 => ['name' => 'mibObjectValueBits',                    'pack' => 'octetArray'],
	438 => ['name' => 'mibObjectValueIPAddress',               'pack' => 'ipv4Address'],
	439 => ['name' => 'mibObjectValueCounter',                 'pack' => 'unsigned64'],
	440 => ['name' => 'mibObjectValueGauge',                   'pack' => 'unsigned32'],
	441 => ['name' => 'mibObjectValueTimeTicks',               'pack' => 'unsigned32'],
	442 => ['name' => 'mibObjectValueUnsigned',                'pack' => 'unsigned32'],
	443 => ['name' => 'mibObjectValueTable',                   'pack' => 'subTemplateList'],
	444 => ['name' => 'mibObjectValueRow',                     'pack' => 'subTemplateList'],
	445 => ['name' => 'mibObjectIdentifier',                   'pack' => 'octetArray'],
	446 => ['name' => 'mibSubIdentifier',                      'pack' => 'unsigned32'],
	447 => ['name' => 'mibIndexIndicator',                     'pack' => 'unsigned64'],
	448 => ['name' => 'mibCaptureTimeSemantics',               'pack' => 'unsigned8'],
	449 => ['name' => 'mibContextEngineID',                    'pack' => 'octetArray'],
	450 => ['name' => 'mibContextName',                        'pack' => 'string'],
	451 => ['name' => 'mibObjectName',                         'pack' => 'string'],
	452 => ['name' => 'mibObjectDescription',                  'pack' => 'string'],
	453 => ['name' => 'mibObjectSyntax',                       'pack' => 'string'],
	454 => ['name' => 'mibModuleName',                         'pack' => 'string'],
	455 => ['name' => 'mobileIMSI',                            'pack' => 'string'],
	456 => ['name' => 'mobileMSISDN',                          'pack' => 'string'],
	457 => ['name' => 'httpStatusCode',                        'pack' => 'unsigned16'],
	458 => ['name' => 'sourceTransportPortsLimit',             'pack' => 'unsigned16'],
	459 => ['name' => 'httpRequestMethod',                     'pack' => 'string'],
	460 => ['name' => 'httpRequestHost',                       'pack' => 'string'],
	461 => ['name' => 'httpRequestTarget',                     'pack' => 'string'],
	462 => ['name' => 'httpMessageVersion',                    'pack' => 'string'],
	463 => ['name' => 'natInstanceID',                         'pack' => 'unsigned32'],
	464 => ['name' => 'internalAddressRealm',                  'pack' => 'octetArray'],
	465 => ['name' => 'externalAddressRealm',                  'pack' => 'octetArray'],
	466 => ['name' => 'natQuotaExceededEvent',                 'pack' => 'unsigned32'],
	467 => ['name' => 'natThresholdEvent',                     'pack' => 'unsigned32'],
	468 => ['name' => 'httpUserAgent',                         'pack' => 'string'],
	469 => ['name' => 'httpContentType',                       'pack' => 'string'],
	470 => ['name' => 'httpReasonPhrase',                      'pack' => 'string'],
	471 => ['name' => 'maxSessionEntries',                     'pack' => 'unsigned32'],
	472 => ['name' => 'maxBIBEntries',                         'pack' => 'unsigned32'],
	473 => ['name' => 'maxEntriesPerUser',                     'pack' => 'unsigned32'],
	474 => ['name' => 'maxSubscribers',                        'pack' => 'unsigned32'],
	475 => ['name' => 'maxFragmentsPendingReassembly',         'pack' => 'unsigned32'],
	476 => ['name' => 'addressPoolHighThreshold',              'pack' => 'unsigned32'],
	477 => ['name' => 'addressPoolLowThreshold',               'pack' => 'unsigned32'],
	478 => ['name' => 'addressPortMappingHighThreshold',       'pack' => 'unsigned32'],
	479 => ['name' => 'addressPortMappingLowThreshold',        'pack' => 'unsigned32'],
	480 => ['name' => 'addressPortMappingPerUserHighThreshold','pack' => 'unsigned32'],
	481 => ['name' => 'globalAddressMappingHighThreshold',     'pack' => 'unsigned32'],
	482 => ['name' => 'vpnIdentifier',                         'pack' => 'octetArray'],
	483 => ['name' => 'bgpCommunity',                          'pack' => 'unsigned32'],
	484 => ['name' => 'bgpSourceCommunityList',                'pack' => 'basicList'],
	485 => ['name' => 'bgpDestinationCommunityList',           'pack' => 'basicList'],
	486 => ['name' => 'bgpExtendedCommunity',                  'pack' => 'octetArray'],
	487 => ['name' => 'bgpSourceExtendedCommunityList',        'pack' => 'basicList'],
	488 => ['name' => 'bgpDestinationExtendedCommunityList',   'pack' => 'basicList'],
	489 => ['name' => 'bgpLargeCommunity',                     'pack' => 'octetArray'],
	490 => ['name' => 'bgpSourceLargeCommunityList',           'pack' => 'basicList'],
	491 => ['name' => 'bgpDestinationLargeCommunityList',      'pack' => 'basicList'],
	492 => ['name' => 'srhFlagsIPv6',                          'pack' => 'unsigned8'],
	493 => ['name' => 'srhTagIPv6',                            'pack' => 'unsigned16'],
	494 => ['name' => 'srhSegmentIPv6',                        'pack' => 'ipv6Address'],
	495 => ['name' => 'srhActiveSegmentIPv6',                  'pack' => 'ipv6Address'],
	496 => ['name' => 'srhSegmentIPv6BasicList',               'pack' => 'basicList'],
	497 => ['name' => 'srhSegmentIPv6ListSection',             'pack' => 'octetArray'],
	498 => ['name' => 'srhSegmentsIPv6Left',                   'pack' => 'unsigned8'],
	499 => ['name' => 'srhIPv6Section',                        'pack' => 'octetArray'],
	500 => ['name' => 'srhIPv6ActiveSegmentType',              'pack' => 'unsigned8'],
	501 => ['name' => 'srhSegmentIPv6LocatorLength',           'pack' => 'unsigned8'],
	502 => ['name' => 'srhSegmentIPv6EndpointBehavior',        'pack' => 'unsigned16'],
	503 => ['name' => 'transportChecksum',                     'pack' => 'unsigned16'],
	504 => ['name' => 'icmpHeaderPacketSection',               'pack' => 'octetArray'],
	505 => ['name' => 'gtpuFlags',                             'pack' => 'unsigned8'],
	506 => ['name' => 'gtpuMsgType',                           'pack' => 'unsigned8'],
	507 => ['name' => 'gtpuTEid',                              'pack' => 'unsigned32'],
	508 => ['name' => 'gtpuSequenceNum',                       'pack' => 'unsigned16'],
	509 => ['name' => 'gtpuQFI',                               'pack' => 'unsigned8'],
	510 => ['name' => 'gtpuPduType',                           'pack' => 'unsigned8'],
	511 => ['name' => 'bgpSourceAsPathList',                   'pack' => 'basicList'],
	512 => ['name' => 'bgpDestinationAsPathList',              'pack' => 'basicList'],
);

$partition = read_config_option('flowview_partition');

$listener  = flowview_db_fetch_row_prepared('SELECT *
	FROM plugin_flowview_devices
	WHERE id = ?',
	[$listener_id]);

flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_device_streams` (
	device_id int(11) unsigned NOT NULL default '0',
	ex_addr varchar(46) NOT NULL default '',
	name varchar(64) NOT NULL default '',
	version varchar(5) NOT NULL default '',
	app_profile varchar(12) NOT NULL default 'auto',
	app_profile_detected varchar(12) NOT NULL default '',
	last_updated timestamp NOT NULL default CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	packets bigint unsigned NOT NULL default '0',
	octets bigint unsigned NOT NULL default '0',
	records bigint unsigned NOT NULL default '0',
	decode_errors bigint unsigned NOT NULL default '0',
	unknown_templates bigint unsigned NOT NULL default '0',
	last_packet timestamp NULL default NULL,
	pps float NOT NULL default '0',
	rps float NOT NULL default '0',
	PRIMARY KEY (device_id, ex_addr))
	ENGINE=InnoDB,
	ROW_FORMAT=DYNAMIC,
	COMMENT='Plugin Flowview - List of Streams coming into each of the listeners'");

flowview_db_execute('DELETE FROM plugin_flowview_device_streams WHERE ex_addr LIKE "%:%"');

flowview_template_tables_create();

flowview_db_execute('DELETE FROM plugin_flowview_device_templates WHERE ex_addr LIKE "%:%"');

if (cacti_sizeof($listener)) {
	/**
	 * Register the master process
	 */
	$taskname = 'child_' . $listener['id'];

	if (!$force && !register_process_start('flowview', $taskname, $config['poller_id'], 315360000)) {
		debug("FATAL: Process already running.  Shutting down");
		exit(0);
	}

	cacti_log("WARNING: Flowview Listener child_$listener_id is starting up", false, 'FLOWVIEW');

	$previous_version    = -1;
	$refresh_seconds     = 300;
	$tmpl_refreshed      = []; // We update the templates every $refresh_seconds per peer

	flowview_db_execute_prepared("UPDATE `plugin_flowview_devices`
		SET last_updated = NOW()
		WHERE id = ?",
		[$listener['id']]);

	while (true) {
		if ($reload) {
			$listener  = flowview_db_fetch_row_prepared('SELECT *
				FROM plugin_flowview_devices
				WHERE id = ?',
				[$listener_id]);

			$reload = false;

			// a listener that was deleted or disabled stops collecting and releases its port, unless forced from the command line
			if (!cacti_sizeof($listener) || (!$force && $listener['enabled'] != 'on')) {
				cacti_log("NOTE: Flowview Listener child_$listener_id is shutting down, as its Listener is disabled or deleted", false, 'FLOWVIEW');

				if (!$force) {
					unregister_process('flowview', $taskname, $config['poller_id'], (int) getmypid());
				}

				exit(0);
			}
		}

		$protocol = strtolower($listener['protocol']);

		/**
		 * This was for legacy stream_socket_server() which is lacking quite
		 * a bit of functionality.  So, we will use the native socket
		 * calls for now.
		 */

		if ($protocol == 'udp') {
			$socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		} else {
			$socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);

			if ($socket !== false) {
				socket_set_nonblock($socket);
			}
		}

if ($socket !== false) {
			if (!@socket_bind($socket, $listener['bind_address'], $listener['port'])) {
				$errno  = socket_last_error($socket);
				$errstr = socket_strerror($errno);

				cacti_log("FATAL: Flowview Listener unable to open port {$listener['port']}! Error: $errstr ($errno)", false, 'FLOWVIEW');

				socket_close($socket);

				if (!$force) {
					unregister_process('flowview', $taskname, $config['poller_id'], (int) getmypid());
				}

				exit(1);
			}

			if ($protocol == 'tcp') {
				socket_listen($socket, 1024);
			}

			$sndbuf = socket_get_option($socket, SOL_SOCKET, SO_SNDBUF);
			$rcvbuf = socket_get_option($socket, SOL_SOCKET, SO_RCVBUF);

			debug(sprintf("The Send buffer is:    %s KBytes\n", (int) $sndbuf/1024));
			debug(sprintf("The Receive buffer is: %s KBytesm\n", (int) $rcvbuf/1024));
		} else {
			$errno  = socket_last_error();
			$errstr = socket_strerror($errno);

			cacti_log("FATAL: Flowview Listener unable to open port! Error: $errstr ($errno)", false, 'FLOWVIEW');

			if (!$force) {
				unregister_process('flowview', $taskname, $config['poller_id'], (int) getmypid());
			}

			exit(1);
		}

		$tcp = ['conns' => [], 'queue' => []];

		while (true) {
			$p = '';

			if ($protocol == 'tcp') {
				/* read from the accepted connection, a message at a time, not from the listening socket */
				$p = flowview_tcp_next_message($socket, $tcp, $peer, fn ($address) => is_valid_peer(get_peer_address($address), $listener['allowfrom']));

				if ($p === null) {
					/* an idle listener still picks up a reload, so a new address or port is bound without waiting for a flow */
					if (!empty($GLOBALS['reload'])) {
						flowview_tcp_close($tcp);

						socket_close($socket);

						break;
					}

					continue;
				}
			} else {
				$status = @socket_recvfrom($socket, $p, 8192, 0, $peer, $listener['port']);

				if ($peer === null || $status === false) {
					/* a read interrupted by SIGHUP picks up the reload without waiting for a flow */
					if (!empty($GLOBALS['reload'])) {
						socket_close($socket);

						break;
					}

					sleep(1);
					continue;
				}
			}

			debug('-----------------------------------------------');
			debug("The buffer is " . strlen($p) . ", The peer is " . $peer);

			/* every flow header starts with a two byte version */
			if (strlen($p) < 2) {
				debug('Flow: Packet too short to hold a version, ignoring it');
				continue;
			}

			$ex_addr = get_peer_address($peer);

			if (!is_valid_peer($ex_addr, $listener['allowfrom'])) {
				cacti_log("WARNING: Flowview Received a packet from an unregistered peer $ex_addr", false, 'FLOWVIEW');
				continue;
			}

			if (!isset($tmpl_refreshed[$ex_addr])) {
				$tmpl_refreshed[$ex_addr] = false;
			}

			if ($start > 0) {
				$end = microtime(true);
				debug('-----------------------------------------------');
				debug(sprintf('Flow: Sleep Time: %0.2f', $end - $start));
			}

			$start = microtime(true);

			/* $reload is set asynchronously by the SIGHUP handler (sig_handler) */
			if ($p !== false && empty($GLOBALS['reload'])) {
				$version = unpack('n', substr($p, 0, 2)) ?: [];

				flowview_stream_stats_packet($ex_addr, strlen($p));

				update_stream_stats($listener['id'], $ex_addr, $version[1], $tmpl_refreshed, $templates, $refresh_seconds);

				debug("Flow: Packet from: $peer v" . $version[1] . " - Len: " . strlen($p));

				database_check_connect();

				if ($version[1] == 5) {
					process_fv5($p, $ex_addr);

					$previous_version = 5;
				} elseif ($version[1] == 9) {
					process_fv9($p, $ex_addr);

					$previous_version = 9;
				} elseif ($version[1] == 10) {
					process_fv10($p, $ex_addr);

					$previous_version = 10;
				} else {
					flowview_stream_stats_count($ex_addr, 'decode_errors');

					$previous_version = -1;
				}

				$end = microtime(true);

				debug(sprintf('Flow: Cycle Time: %0.2f', $end - $start));

				$start = microtime(true);
			} else {
				flowview_tcp_close($tcp);

				socket_close($socket);

				break;
			}

			if (!$tmpl_refreshed[$ex_addr]) {
				$stored = false;

				foreach ($templates as $tkey => $list) {
					[$t_addr, $t_domain] = flowview_template_key_parts((string) $tkey);

					if ($t_addr !== $ex_addr) {
						continue;
					}

					foreach ($list as $template_id => $t) {
						$meta = $tmeta[$tkey][$template_id] ?? [];

						flowview_template_record((int) $listener['id'], $ex_addr, $t_domain, (int) $template_id, $t,
							!empty($meta['supported']), !empty($meta['app']), !empty($meta['options']), true);

						$stored = true;
					}
				}

				$tmpl_refreshed[$ex_addr] = $stored;
			}
		}
	}
}

exit(0);

/**
 * The next export message from a TCP listener.  Every exporter's connection
 * is kept and read from when it has data, and its stream is split into
 * messages, so one exporter that keeps its session open does not shut out
 * the others.
 *
 * @param Socket        $socket  The listening socket
 * @param array         $tcp     The open connections, as conns, and the messages read but not yet returned, as queue
 * @param mixed         $peer    Set to the address of the exporter the message came from
 * @param callable|null $allowed Whether an exporter address may connect, checked as it connects
 *
 * @return string|null A message, or null when there is none yet
 */
function flowview_tcp_next_message($socket, array &$tcp, &$peer, ?callable $allowed = null): ?string {
	$tcp += ['conns' => [], 'queue' => []];

	if (cacti_sizeof($tcp['queue'])) {
		[$message, $peer] = array_shift($tcp['queue']);

		return $message;
	}

	$read = [$socket];

	foreach ($tcp['conns'] as $conn) {
		$read[] = $conn['socket'];
	}

	$write  = null;
	$except = null;

	// waits up to a second, so signals are still handled while every exporter is idle
	if (!@socket_select($read, $write, $except, 1)) {
		return null;
	}

	foreach ($read as $ready) {
		if ($ready === $socket) {
			$accepted = @socket_accept($socket);

			if ($accepted === false) {
				continue;
			}

			if (cacti_sizeof($tcp['conns']) >= 256) {
				socket_close($accepted);

				continue;
			}

			$address = '';
			$port    = 0;

			socket_getpeername($accepted, $address, $port);

			// a host the Listener does not allow is turned away at once, so it can not hold a connection slot
			if ($allowed !== null && !$allowed($address)) {
				socket_close($accepted);

				continue;
			}

			$tcp['conns'][spl_object_id($accepted)] = ['socket' => $accepted, 'buffer' => '', 'peer' => $address];

			continue;
		}

		$id    = spl_object_id($ready);
		$chunk = '';
		$bytes = @socket_recv($ready, $chunk, 65535, 0);

		if ($bytes === false && in_array(socket_last_error($ready), [SOCKET_EAGAIN, SOCKET_EWOULDBLOCK, SOCKET_EINTR], true)) {
			socket_clear_error($ready);

			continue;
		}

		$tcp['conns'][$id]['buffer'] .= (string) $chunk;

		// closed, failed, or more than a whole IPFIX message that never completes
		if (!$bytes || strlen($tcp['conns'][$id]['buffer']) > 262144) {
			socket_close($ready);
			unset($tcp['conns'][$id]);

			continue;
		}

		foreach (flowview_tcp_split_messages($tcp['conns'][$id]['buffer']) as $message) {
			$tcp['queue'][] = [$message, $tcp['conns'][$id]['peer']];
		}
	}

	if (cacti_sizeof($tcp['queue'])) {
		[$message, $peer] = array_shift($tcp['queue']);

		return $message;
	}

	return null;
}

/**
 * Closes every exporter connection of a TCP listener.
 *
 * @param array $tcp The state flowview_tcp_next_message() keeps
 *
 * @return void
 */
function flowview_tcp_close(array &$tcp): void {
	foreach ($tcp['conns'] ?? [] as $conn) {
		socket_close($conn['socket']);
	}

	$tcp = ['conns' => [], 'queue' => []];
}

/**
 * @param mixed $listener_id
 * @param mixed $ex_addr
 * @param mixed $version
 * @param mixed $tmpl_refreshed
 * @param mixed $templates
 * @param mixed $refresh_seconds
 *
 * @return void
 */
function update_stream_stats($listener_id, $ex_addr, $version, &$tmpl_refreshed, &$templates, $refresh_seconds): void {
	global $config, $tlengths, $tmeta, $tseen, $tfields;

	static $stream_refreshed; // We update the heartbeat every $refresh_seconds per peer
	static $sstart;           // Array of ex_addr start times
	static $ssend;            // Array of ex_addr end times
	static $lversion;         // Array of ex_addr end times

	if (!isset($sstart[$ex_addr])) {
		$sstart[$ex_addr] = time();
	}

	if (!isset($stream_refreshed[$ex_addr])) {
		$stream_refreshed[$ex_addr] = false;
	}

	if (!isset($lversion[$ex_addr]) || (isset($lversion[$ex_addr]) && $version != $lversion[$ex_addr])) {
		debug('Flow: Detecting version initialization/change to v' . $version);

		/* only this exporter's templates, every other exporter keeps its own */
		foreach (array_keys((array) $templates) as $tkey) {
			if (strpos((string) $tkey, $ex_addr . '/') === 0) {
				unset($templates[$tkey], $tlengths[$tkey], $tmeta[$tkey], $tseen[$tkey], $tfields[$tkey]);
			}
		}

		$stream_refreshed[$ex_addr] = false;
		$tmpl_refreshed[$ex_addr]   = false;
	}

	if (!$stream_refreshed[$ex_addr] || $ssend[$ex_addr] - $sstart[$ex_addr] > $refresh_seconds) {
		cacti_log(sprintf('Updating Listener:%s for ex_addr:%s', $listener_id, $ex_addr), false, 'FLOWVIEW', POLLER_VERBOSITY_MEDIUM);

		$sstart[$ex_addr] = time();

		if ($version == 5) {
			$db_version = 'v5';
		} elseif ($version == 9) {
			$db_version = 'v9';
		} elseif ($version == 10) {
			$db_version = 'IPFIX';
		}

		if (!isset($db_version)) {
			if ((is_string($version) && strlen($version) > 0) || is_numeric($version)) {
				$db_version = substr((string) $version, 0, 5);
			} else {
				$db_version = 'N/A';
			}
		}

		$name = gethostbyaddr($ex_addr);

		/* the PTR record is the exporter's to choose, only keep a real hostname */
		if (!is_string($name) || !preg_match('/^[A-Za-z0-9._:-]{1,253}$/', $name)) {
			$name = $ex_addr;
		}

		if ($name == $ex_addr) {
			$name = sprintf('Stream [%s]', $ex_addr);
		}

		// the database's clock, which the stale checks of the Dashboard and Inbound Streams compare it with
		flowview_db_execute_prepared("INSERT INTO `plugin_flowview_device_streams`
			(device_id, ex_addr, name, version, last_updated) VALUES (?, ?, IF(name = '', ?, name), ?, NOW())
			ON DUPLICATE KEY UPDATE
				version = VALUES(version),
				name = VALUES(name),
				last_updated = VALUES(last_updated)",
			[$listener_id, $ex_addr, $name, $db_version]);

		flowview_stream_stats_flush((int) $listener_id, $ex_addr);

		flowview_stream_prune((int) $listener_id);

		heartbeat_process('flowview', 'child_' . $listener_id, $config['poller_id']);

		flowview_db_execute_prepared("UPDATE `plugin_flowview_devices`
			SET last_updated = NOW()
			WHERE id = ?",
			[$listener_id]);
	}

	$lversion[$ex_addr]         = $version;
	$ssend[$ex_addr]            = time();
	$stream_refreshed[$ex_addr] = true;
}

/**
 * @param mixed $peer
 * @param mixed $range
 *
 * @return mixed
 */
function is_valid_peer($peer, $range) {
	return flowview_peer_allowed((string) $peer, (string) $range);
}

/**
 * @return void
 */
function database_check_connect(): void {
	global $config;

	flowview_determine_config();

	require($config['include_path'] . '/config.php');

	/** @var string $database_hostname */
	/** @var string $database_username */
	/** @var string $database_password */
	/** @var string $database_default */
	/** @var string $database_type */
	/** @var string $database_port */
	/** @var string $database_retries */
	/** @var string $database_ssl */
	/** @var string $database_ssl_key */
	/** @var string $database_ssl_cert */
	/** @var string $database_ssl_ca */

	$connection_good = flowview_db_fetch_cell('SELECT 1');

	if (empty($connection_good)) {
		$cnn_id = flowview_get_connection(false);

		flowview_db_close($cnn_id);

		while(true) {
			$cnn_id = flowview_db_connect_real(
				$database_hostname,
				$database_username,
				$database_password,
				$database_default,
				$database_type,
				$database_port,
				(int) $database_retries,
				$database_ssl,
				$database_ssl_key,
				$database_ssl_cert,
				$database_ssl_ca
			);

			if (!is_object($cnn_id)) {
				sleep(1);
			} else {
				break;
			}
		}
	}
}

/**
 * @param mixed $p
 * @param mixed $ex_addr
 *
 * @return void
 */
function process_fv5($p, $ex_addr): void {
	global $listener_id;

	flowview_connect();

	/* process header */
	$header_len  = 24;

	if (strlen($p) < $header_len) {
		flowview_stream_stats_count($ex_addr, 'decode_errors');

		return;
	}

	$header = unpack('nversion/ncount/Nsysuptime/Nunix_secs/Nunix_nsecs/Nflow_sequence/Cengine_type/Cengine_id/nsample_int', substr($p, 0, 24)) ?: [];

	/* prepare to process records */
	$records     = flowview_v5_record_count(strlen($p), (int) $header['count']);
	$flows       = 1;

	if ($records < $header['count']) {
		debug(sprintf('Flow: v5 header counts %d records, the packet holds %d', $header['count'], $records));

		flowview_stream_stats_count($ex_addr, 'decode_errors');
	}
	$flowrec_len = 48;
	$flowtime    = $header['unix_secs'];
	$sql         = [];
	$sql_prefix  = '';

	debug('Flow: Processing v5 Data, Records: ' . $records);

	flowview_stream_stats_count($ex_addr, 'records', (int) $records);

	for ($i = 0; $i < $records; $i++) {
		$flowrec = substr($p, $header_len + ($i * $flowrec_len), $flowrec_len);

		$data = unpack('C4src_addr/C4dst_addr/C4nexthop/nsrc_if/ndst_if/NdPkts/NdOctets/NFirst/NLast/nsrc_port/ndst_port/Cblank/Cflags/Cprotocol/Ctos/nsrc_as/ndst_as/Csrc_prefix/Cdst_prefix', $flowrec) ?: [];

		$flowtime    = $header['unix_secs'] + ($header['unix_nsecs'] / 1000000000);
		$time        = time();
		$sysuptime   = $header['sysuptime'];

		$src_addr = $data['src_addr1'] . '.' . $data['src_addr2'] . '.' . $data['src_addr3'] . '.' . $data['src_addr4'];
		$dst_addr = $data['dst_addr1'] . '.' . $data['dst_addr2'] . '.' . $data['dst_addr3'] . '.' . $data['dst_addr4'];
		$nexthop  = $data['nexthop1']  . '.' . $data['nexthop2']  . '.' . $data['nexthop3']  . '.' . $data['nexthop4'];
		$ex_addr  = $ex_addr;

		[$start_date, $end_date] = flowview_v5_flow_dates($data['First'], $data['Last'], $sysuptime, $flowtime);

		$sql_prefix = get_sql_prefix($flowtime);

		$src_domain  = flowview_get_dns_from_ip($src_addr, 100);
		$src_rdomain = flowview_get_rdomain_from_domain($src_domain);

		$dst_domain  = flowview_get_dns_from_ip($dst_addr, 100);
		$dst_rdomain = flowview_get_rdomain_from_domain($dst_domain);

		$src_rport  = flowview_translate_port($data['src_port'], false, false);
		$dst_rport  = flowview_translate_port($data['dst_port'], false, false);

		if ($data['dPkts'] > 0) {
			$pps = round($data['dOctets'] / $data['dPkts'], 3);
		} else {
			$pps = 0;
		}

		$sql[] = '(' .
			$listener_id                    . ', ' .
			'0'                             . ', ' .
			db_qstr($header['engine_type']) . ', ' .
			db_qstr($header['engine_id'])   . ', ' .
			db_qstr($header['sample_int'])  . ', ' .
			db_qstr($ex_addr)               . ', ' .
			db_qstr($header['sysuptime'])   . ', ' .

			'INET6_ATON(' . db_qstr($src_addr) . ')' . ', ' .

			db_qstr($src_domain)            . ', ' .
			db_qstr($src_rdomain)           . ', ' .
			db_qstr(flowview_geo_fill_as($data['src_as'], $src_addr)) . ', ' .
			db_qstr($data['src_if'])        . ', ' .
			db_qstr($data['src_prefix'])    . ', ' .
			db_qstr($data['src_port'])      . ', ' .
			db_qstr($src_rport)             . ', ' .

			'INET6_ATON(' . db_qstr($dst_addr) . ')' . ', ' .

			db_qstr($dst_domain)            . ', ' .
			db_qstr($dst_rdomain)           . ', ' .
			db_qstr(flowview_geo_fill_as($data['dst_as'], $dst_addr)) . ', ' .
			db_qstr($data['dst_if'])        . ', ' .
			db_qstr($data['dst_prefix'])    . ', ' .
			db_qstr($data['dst_port'])      . ', ' .
			db_qstr($dst_rport)             . ', ' .

			db_qstr($nexthop)               . ', ' .
			db_qstr($data['protocol'])      . ', ' .
			db_qstr($start_date)            . ', ' .
			db_qstr($end_date)              . ', ' .

			$flows                          . ', ' .

			db_qstr($data['dPkts'])         . ', ' .
			db_qstr($data['dOctets'])       . ', ' .

			$pps                            . ', ' .

			db_qstr($data['tos'])           . ', ' .
			db_qstr($data['flags'])         .

			/* NetFlow v5 has no NAT fields; fill the shared post-NAT columns with defaults when present */
			flowview_nat_value_segment('', '', '', '0', '', '', '', '0') .

			/* nor an application */
			flowview_app_value_segment(0) . ')';
	}

	if (cacti_sizeof($sql)) {
		debug('Flow: Writing Records: ' . cacti_sizeof($sql));
		flowview_db_execute($sql_prefix . implode(' ,', $sql));
	}
}

/**
 * @param mixed $string
 *
 * @return void
 */
function debug($string): void {
	global $debug;

	if ($debug) {
		print trim($string) . PHP_EOL;
	}
}

/**
 * process_fv9 - Process a NetFlow v9 packet.
 *
 * @param mixed $p
 * @param mixed $ex_addr
 *
 * @return void
 */
function process_fv9($p, $ex_addr): void {
	process_template_flows((string) $p, (string) $ex_addr, 9);
}

/**
 * process_template_flows - Process a NetFlow v9 or IPFIX packet.  Every set is
 * stepped through by its length, so template, options template and data sets
 * may come in any order and any number.  Templates are kept per exporter and
 * source id (v9) or observation domain (IPFIX), as template ids are only
 * unique within those.
 *
 * Data sets of a flow template become raw flow rows, with the application
 * id when the template carries one.  Data sets of an options template, or of
 * a vendor's own mapping templates, name the applications instead.
 *
 * @param string $p       The packet
 * @param string $ex_addr The exporter
 * @param int    $version 9 or 10
 *
 * @return void
 */
function process_template_flows(string $p, string $ex_addr, int $version): void {
	global $templates, $tlengths, $tmeta, $tseen, $listener_id;

	flowview_connect();

	if ($version == 9) {
		if (strlen($p) < 20) {
			return;
		}

		$header    = unpack('nversion/ncount/Nsysuptime/Nunix_seconds/Nseq_num/Nsource_id', substr($p, 0, 20)) ?: [];
		$i         = 20;
		$end       = strlen($p);
		$flowtime  = $header['unix_seconds'];
		$sysuptime = $header['sysuptime'];
		$domain    = $header['source_id'];
		$sets      = [0, 1];
	} else {
		if (strlen($p) < 16) {
			return;
		}

		$header    = unpack('nversion/nlength/Nexporttime/Nseq_num/Ndomainid', substr($p, 0, 16)) ?: [];
		$i         = 16;
		$end       = min(strlen($p), $header['length']);
		$flowtime  = $header['exporttime'];
		$sysuptime = 0;
		$domain    = $header['domainid'];
		$sets      = [2, 3];
	}

	$tkey = flowview_template_key($ex_addr, (int) $domain);

	/* a domain is only kept once it has a template, so packets of new domains alone take no memory */
	if (isset($templates[$tkey])) {
		$tseen[$tkey] = time();
	}

	$sql        = [];
	$sql_prefix = get_sql_prefix($flowtime);
	$profile    = flowview_stream_app_profile($ex_addr);

	debug(sprintf('Flow: Processing v%d Data, Bytes: %d, Domain: %d', $version, $end, $domain));

	while ($i + 4 <= $end) {
		$fsid    = flowview_u16($p, $i);
		$fslen   = flowview_u16($p, $i + 2);
		$set_end = $i + $fslen;

		if ($fslen < 4 || $set_end > $end) {
			debug("Flow: ERROR: Bad Set with FSId:$fsid Length:$fslen");

			flowview_stream_stats_count($ex_addr, 'decode_errors');

			break;
		}

		if ($fsid == $sets[0] || $fsid == $sets[1]) {
			debug('Flow: ' . ($fsid == $sets[1] ? 'Options ' : '') . 'Template Set Found, Length: ' . $fslen);

			foreach (flowview_parse_template_set($p, $i + 4, $set_end, $version, $fsid == $sets[1]) as $template) {
				flowview_store_template($tkey, $ex_addr, $template);
			}
		} elseif ($fsid > 255) {
			if (isset($templates[$tkey][$fsid])) {
				$meta    = $tmeta[$tkey][$fsid];
				$records = flowview_decode_data_set($p, $i + 4, $set_end, $templates[$tkey][$fsid], $tlengths[$tkey][$fsid], $version);

				debug(sprintf('Flow: Template %d, Records: %d', $fsid, cacti_sizeof($records)));

				flowview_stream_stats_count($ex_addr, 'records', $meta['flow'] ? cacti_sizeof($records) : 0);

				foreach ($records as $data) {
					if (!$meta['flow']) {
						flowview_app_learn_record($data, $fsid, $ex_addr, $profile['profile'], $profile['juniper']);

						if ($meta['options']) {
							flowview_options_learn_record((int) $listener_id, $ex_addr, (int) $domain, $data);
						}

						continue;
					}

					$app_id = $meta['app'] ? flowview_record_app_id($data, $ex_addr, $profile) : 0;
					$result = process_v9_v10($data, $ex_addr, $flowtime, $fsid, $sysuptime, $app_id);

					if ($result !== false) {
						$sql[] = $result;
					} else {
						debug("Flow: ERROR: Bad Record with FSId:$fsid");

						flowview_stream_stats_count($ex_addr, 'decode_errors');
					}
				}
			} else {
				debug("Flow: Template $fsid Not Found, Skipping");

				flowview_stream_stats_count($ex_addr, 'unknown_templates');
			}
		} else {
			debug("Flow: Skipping Set with FSId:$fsid");
		}

		$i = $set_end;
	}

	if (cacti_sizeof($sql)) {
		debug('Flow: Writing Records: ' . cacti_sizeof($sql));
		flowview_db_execute($sql_prefix . implode(', ', $sql));
	}

	flowview_app_flush_hours();
}

/**
 * flowview_store_template - Keep a template that was just received, or forget
 * one that was withdrawn, and record it for its exporter and domain: whether
 * it is supported, carries an application, or is an options template.
 *
 * @param string $tkey     The exporter and domain the template belongs to
 * @param string $ex_addr  The exporter
 * @param array  $template From flowview_parse_template_set()
 *
 * @return void
 */
function flowview_store_template(string $tkey, string $ex_addr, array $template): void {
	global $templates, $tlengths, $tmeta, $tseen, $tfields, $listener_id;

	$tid = $template['id'];

	if ($template['withdraw']) {
		if (isset($templates[$tkey][$tid])) {
			$tfields[$tkey] -= cacti_sizeof($templates[$tkey][$tid]);
		}

		unset($templates[$tkey][$tid], $tlengths[$tkey][$tid], $tmeta[$tkey][$tid]);

		if (empty($templates[$tkey])) {
			unset($templates[$tkey], $tlengths[$tkey], $tmeta[$tkey], $tseen[$tkey], $tfields[$tkey]);
		}

		debug("Flow: Template $tid Withdrawn");

		return;
	}

	if (!flowview_template_cache_room($templates, $tlengths, $tmeta, $tseen, $tfields, $tkey, (int) $tid, cacti_sizeof($template['fields']), FLOWVIEW_TEMPLATES_PER_KEY, FLOWVIEW_TEMPLATES_TOTAL, FLOWVIEW_TEMPLATE_FIELDS)) {
		static $refused = [];

		if (!isset($refused[$tkey]) && cacti_sizeof($refused) < FLOWVIEW_TEMPLATES_PER_KEY) {
			$refused[$tkey] = true;

			cacti_log(sprintf('WARNING: Listener:%s Exporter:%s sent more templates, or larger ones, than the collector keeps (%d templates for each exporter domain, %d in all, %d fields in all), the templates past that are not kept', $listener_id, $tkey, FLOWVIEW_TEMPLATES_PER_KEY, FLOWVIEW_TEMPLATES_TOTAL, FLOWVIEW_TEMPLATE_FIELDS), false, 'FLOWVIEW');
		}

		return;
	}

	$fields = $template['fields'];
	$keys   = array_column($fields, 'key');
	$app    = flowview_template_has_application($fields);

	// a template without any address is a mapping table, not flows
	$flow = !$template['options'] && (in_array(8, $keys, true) || in_array(12, $keys, true) || in_array(27, $keys, true) || in_array(28, $keys, true));

	// options templates are supported when FlowView learns from them
	$supported = $template['options'] ? cacti_sizeof(flowview_options_template_kinds($fields)) > 0 : flowview_template_supported($fields, $tid);

	$tseen[$tkey]           = time();
	$templates[$tkey][$tid] = $fields;
	$tlengths[$tkey][$tid]  = $template['length'];
	$tmeta[$tkey][$tid]     = ['options' => $template['options'], 'flow' => $flow, 'app' => $app, 'supported' => $supported];

	debug(sprintf('Flow: Template %d Captured, Fields: %d, Size: %d%s%s', $tid, cacti_sizeof($fields), $template['length'],
		$template['options'] ? ', Options' : '', $app ? ', Application' : ''));

	[, $domain] = flowview_template_key_parts($tkey);

	flowview_template_record((int) $listener_id, $ex_addr, $domain, (int) $tid, $fields, $supported, $app, (bool) $template['options']);

	if ($template['options']) {
		return;
	}

	$profile = flowview_app_detect_profile($fields);

	if ($profile != 'auto') {
		flowview_stream_app_detected($ex_addr, $profile);
	}
}

/**
 * flowview_stream_profile_columns - Whether the streams table has the
 * application decoder profile columns yet, which the upgrade adds.
 *
 * @return bool
 */
function flowview_stream_profile_columns(): bool {
	static $exists = null;

	if ($exists === null) {
		$exists = (bool) flowview_db_column_exists('plugin_flowview_device_streams', 'app_profile', false);
	}

	return $exists;
}

/**
 * flowview_stream_app_profile - The application decoder profile of a stream:
 * the one an administrator set on it, otherwise the one detected from its
 * templates and values.  It is read again every 5 minutes, so a change made
 * in the console is picked up without restarting the listener.
 *
 * @param string $ex_addr
 *
 * @return array profile, and juniper when the stream sends Juniper AppIDs
 */
function flowview_stream_app_profile(string $ex_addr): array {
	global $listener_id, $flowview_stream_profiles;

	static $checked = [];

	if (!isset($checked[$ex_addr]) || time() - $checked[$ex_addr] >= 300) {
		$row = [];

		if (flowview_stream_profile_columns()) {
			$row = flowview_db_fetch_row_prepared('SELECT app_profile, app_profile_detected
				FROM plugin_flowview_device_streams
				WHERE device_id = ?
				AND ex_addr = ?',
				[$listener_id, $ex_addr]);
		}

		$flowview_stream_profiles[$ex_addr] = [
			'configured' => is_array($row) && !empty($row['app_profile']) ? $row['app_profile'] : 'auto',
			'detected'   => is_array($row) && !empty($row['app_profile_detected']) ? $row['app_profile_detected'] : ($flowview_stream_profiles[$ex_addr]['detected'] ?? ''),
		];

		$checked[$ex_addr] = time();
	}

	$stream  = $flowview_stream_profiles[$ex_addr];
	$profile = $stream['configured'] != 'auto' ? $stream['configured'] : ($stream['detected'] != '' ? $stream['detected'] : 'auto');

	return [
		'profile' => $profile,
		'juniper' => $profile == 'juniper' || $stream['detected'] == 'juniper',
	];
}

/**
 * flowview_stream_app_detected - Remember the decoder profile detected for a
 * stream, so the console can show it and the listener keeps it on restart.
 *
 * @param string $ex_addr
 * @param string $profile
 *
 * @return void
 */
function flowview_stream_app_detected(string $ex_addr, string $profile): void {
	global $listener_id, $flowview_stream_profiles;

	flowview_stream_app_profile($ex_addr);

	if (($flowview_stream_profiles[$ex_addr]['detected'] ?? '') === $profile) {
		return;
	}

	$flowview_stream_profiles[$ex_addr]['detected'] = $profile;

	if (flowview_stream_profile_columns()) {
		flowview_db_execute_prepared('UPDATE plugin_flowview_device_streams
			SET app_profile_detected = ?
			WHERE device_id = ?
			AND ex_addr = ?',
			[$profile, $listener_id, $ex_addr]);
	}

	cacti_log(sprintf('NOTE: FlowView Listener %s detected the %s application profile for Stream %s', $listener_id, $profile, $ex_addr), false, 'FLOWVIEW', POLLER_VERBOSITY_MEDIUM);
}

/**
 * flowview_record_app_id - The application id of a flow record, from the
 * applicationId or the vendor equivalent the record carries.
 *
 * @param array  $data    The decoded record
 * @param string $ex_addr The exporter
 * @param array  $profile From flowview_stream_app_profile()
 *
 * @return int
 */
function flowview_record_app_id(array $data, string $ex_addr, array $profile): int {
	$identity = flowview_app_identity($data, $ex_addr, $profile['profile'], $profile['juniper']);

	if ($identity === null) {
		return 0;
	}

	// a zero engine byte only ever comes from a Juniper AppID
	if ($identity['namespace'] == 'juniper' && !$profile['juniper'] && $profile['profile'] == 'auto' && isset($data[95])) {
		flowview_stream_app_detected($ex_addr, 'juniper');
	}

	return flowview_app_lookup($identity);
}

/**
 * flowview_app_flush_hours - Tell the NBAR summaries which hours received
 * flows with an application, so a summary built before late flows arrived
 * is built again.  The hours are written at most every 10 seconds rather
 * than for every packet.
 *
 * @param bool $force Write them now
 *
 * @return void
 */
function flowview_app_flush_hours(bool $force = false): void {
	global $flowview_app_hours, $listener_id;

	static $last  = 0;
	static $table = null;

	if (!cacti_sizeof($flowview_app_hours) || (!$force && time() - $last < 10)) {
		return;
	}

	$last = time();

	if ($table === null) {
		$table = (bool) flowview_db_table_exists('plugin_flowview_nbar_hours', false);
	}

	if ($table) {
		$values = [];

		foreach (array_keys($flowview_app_hours) as $hour) {
			$values[] = '(' . (int) $listener_id . ', ' . (int) $hour . ', 1, -1)';
		}

		flowview_db_execute('INSERT INTO plugin_flowview_nbar_hours
			(listener_id, hour, revision, built)
			VALUES ' . implode(', ', $values) . '
			ON DUPLICATE KEY UPDATE revision = revision + 1');
	}

	$flowview_app_hours = [];
}

/**
 * flowview_app_value_segment - The trailing app_id VALUES fragment of a raw
 * partition INSERT, or nothing when the partition has no app_id column yet,
 * so the tuple always matches the column list get_sql_prefix() chose.
 *
 * @param int $app_id
 *
 * @return string
 */
function flowview_app_value_segment(int $app_id): string {
	global $flowview_app_column_active;

	return empty($flowview_app_column_active) ? '' : ', ' . $app_id;
}

/**
 * @param mixed $flowtime
 *
 * @return string
 */
function get_sql_prefix($flowtime): string {
	global $partition, $flowview_nat_columns_active, $flowview_app_column_active;
	static $last_table   = '';
	static $last_checked = 0;

	flowview_connect();

	$flowtime       = intval($flowtime);
	$partition_time = flowview_partition_time($flowtime, time(), (int) read_config_option('flowview_retention'));

	if ($partition_time != $flowtime) {
		static $clock_logged = 0;

		if (time() - $clock_logged >= 3600) {
			$clock_logged = time();

			cacti_log(sprintf('WARNING: Listener:%s received flows dated %s, outside the Data Retention Policy, and stored them in the partition of the current time. Check the clock of the exporter.', $GLOBALS['listener_id'] ?? 0, date('Y-m-d H:i:s', $flowtime)), false, 'FLOWVIEW');
		}

		$flowtime = $partition_time;
	}

	if ($partition == 0) {
		$suffix = date('Y', $flowtime) . substr('000' . date('z', $flowtime), -3);
	} else {
		$suffix = date('Y', $flowtime) . substr('000' . date('z', $flowtime), -3) . date('H', $flowtime);
	}

	$table = 'plugin_flowview_raw_' . $suffix;
	$now   = time();

	// flow_collector.php is a long-lived daemon, not a short web request, so
	// a plain "recheck only when $table changes" gate can stay stuck on a
	// stale "not upgraded" result for as long as the daemon keeps writing to
	// the same partition: if the standalone cli/upgrade_nat_columns.php
	// utility backfills that partition's NAT columns while the collector is
	// still on it, NAT data would otherwise be silently dropped until the
	// daemon restarts. Recheck at most once every 5 minutes even when the
	// table hasn't changed, to bound that staleness window.
	if ($table != $last_table || ($now - $last_checked) >= 300) {
		if (!flowview_db_table_exists($table)) {
			create_raw_partition($table);
			$flowview_nat_columns_active = true;
			$flowview_app_column_active  = true;
		} else {
			/* Pre-existing partitions from before issue#110 lack the NAT
			   columns. Backfilling them here with an ALTER TABLE would run
			   synchronously on the collector's ingest path and, on a large
			   raw partition, can stall inserts long enough to lose incoming
			   flows. Only check whether the columns are already present;
			   the actual backfill is intentionally left to the standalone
			   cli/upgrade_nat_columns.php utility. A direct, uncached
			   check is used here (rather than flowview_nat_columns_supported()'s
			   per-table cache) so the periodic recheck above actually picks
			   up a backfill that happened after the first check. */
			$flowview_nat_columns_active = flowview_db_column_exists($table, 'post_nat_src_addr', false);

			/* The application id follows protocol, and the upgrade adds it
			   to the live partition and cli/applications.php to older
			   ones.  Until a partition has it, its rows are stored without
			   their application, as with the NAT columns. */
			$flowview_app_column_active = flowview_db_column_exists_now($table, 'app_id');
		}

		$last_checked = $now;
	}

	$last_table = $table;

	$columns = 'listener_id, template_id, engine_type, engine_id, sampling_interval, ex_addr, sysuptime, src_addr, src_domain, src_rdomain, src_as, src_if, src_prefix, src_port, src_rport, dst_addr, dst_domain, dst_rdomain, dst_as, dst_if, dst_prefix, dst_port, dst_rport, nexthop, protocol, start_time, end_time, flows, packets, bytes, bytes_ppacket, tos, flags';

	/* Table not yet upgraded with the NAT columns: omit them from the
	   insert entirely rather than failing with an unknown-column error.
	   Reports against this partition simply see no NAT data until it is
	   backfilled (see flowview_nat_safe_sql() in functions.php). */
	if ($flowview_nat_columns_active) {
		$columns .= ', post_nat_src_addr, post_nat_src_domain, post_nat_src_rdomain, post_nat_src_port, post_nat_dst_addr, post_nat_dst_domain, post_nat_dst_rdomain, post_nat_dst_port';
	}

	if ($flowview_app_column_active) {
		$columns .= ', app_id';
	}

	return 'INSERT INTO ' . $table . ' (' . $columns . ') VALUES ';
}

/**
 * process_fv10 - Process an IPFIX packet.
 *
 * @param mixed $p
 * @param mixed $ex_addr
 *
 * @return void
 */
function process_fv10($p, $ex_addr): void {
	process_template_flows((string) $p, (string) $ex_addr, 10);
}

/**
 * @param mixed $data
 * @param mixed $ex_addr
 * @param mixed $flowtime
 * @param mixed $fsid
 * @param int $sysuptime
 * @param int $app_id    The application of the flow, 0 for none
 *
 * @return mixed
 */
function process_v9_v10($data, $ex_addr, $flowtime, $fsid, int $sysuptime = 0, int $app_id = 0) {
	global $listener_id, $partition, $flow_fields, $flowview_app_hours;

	$flows = 1;

	if (isset($data[$flow_fields['src_addr_ipv6']])) {
		$src_addr = $data[$flow_fields['src_addr_ipv6']];

		if (isset($data[$flow_fields['src_prefix_ipv6']])) {
			$src_prefix = $data[$flow_fields['src_prefix_ipv6']];
		} else {
			$src_prefix = 0;
		}
	} elseif (isset($data[$flow_fields['src_addr']])) {
		$src_addr = $data[$flow_fields['src_addr']];

		if (isset($data[$flow_fields['src_prefix']])) {
			$src_prefix = $data[$flow_fields['src_prefix']];
		} else {
			$src_prefix = 0;
		}
	} else {
		cacti_log('The Source Address is not set', false, 'FLOWVIEW');
		return false;
	}

	if (isset($data[$flow_fields['dst_addr_ipv6']])) {
		$dst_addr = $data[$flow_fields['dst_addr_ipv6']];

		if (isset($data[$flow_fields['dst_prefix_ipv6']])) {
			$dst_prefix = $data[$flow_fields['dst_prefix_ipv6']];
		} else {
			$dst_prefix = 0;
		}
	} elseif (isset($data[$flow_fields['dst_addr']])) {
		$dst_addr = $data[$flow_fields['dst_addr']];

		if (isset($data[$flow_fields['dst_prefix']])) {
			$dst_prefix = $data[$flow_fields['dst_prefix']];
		} else {
			$dst_prefix = 0;
		}
	} else {
		cacti_log('The Destination Address is not set', false, 'FLOWVIEW');
		return false;
	}

	// an address field whose template length is not the width of an address decodes to nothing
	if ($src_addr === '' || $dst_addr === '') {
		static $logged = [];

		// once for each template of an exporter, the rest are counted as decode errors
		if (!isset($logged[$ex_addr][$fsid])) {
			$logged[$ex_addr][$fsid] = true;

			cacti_log(sprintf('WARNING: FlowView skipped the records of template %s from %s, as its template gives an address field a length that is not the length of an address', $fsid, $ex_addr), false, 'FLOWVIEW');
		}

		return false;
	}

	/**
	 * Post-NAT (translated) addresses/ports - issue#110.  Unlike src/dst,
	 * these are genuinely optional: many vendors (notably Cisco ASA/FTD
	 * NSEL) split a NAT'd flow across a "Creation" template (which has the
	 * NAT fields) and a "Teardown" template (which has the byte/packet
	 * counts but not the NAT fields), so absence here is normal and must
	 * not fail the record.
	 */
	if (isset($data[$flow_fields['post_nat_src_addr_ipv6']])) {
		$post_nat_src_addr = $data[$flow_fields['post_nat_src_addr_ipv6']];
	} elseif (isset($data[$flow_fields['post_nat_src_addr']])) {
		$post_nat_src_addr = $data[$flow_fields['post_nat_src_addr']];
	} else {
		$post_nat_src_addr = '';
	}

	if (isset($data[$flow_fields['post_nat_dst_addr_ipv6']])) {
		$post_nat_dst_addr = $data[$flow_fields['post_nat_dst_addr_ipv6']];
	} elseif (isset($data[$flow_fields['post_nat_dst_addr']])) {
		$post_nat_dst_addr = $data[$flow_fields['post_nat_dst_addr']];
	} else {
		$post_nat_dst_addr = '';
	}

	if (isset($data[$flow_fields['nexthop_ipv6']])) {
		$nexthop = $data[$flow_fields['nexthop_ipv6']];
	} elseif (isset($data[$flow_fields['nexthop']])) {
		$nexthop = $data[$flow_fields['nexthop']];
	} else {
		$nexthop = '';
	}

	[$start_date, $end_date, $sysuptime] = flowview_flow_dates($data, $flow_fields, $flowtime, $sysuptime);

	$src_domain  = flowview_get_dns_from_ip($src_addr, 100);
	$src_rdomain = flowview_get_rdomain_from_domain($src_domain);

	$dst_domain  = flowview_get_dns_from_ip($dst_addr, 100);
	$dst_rdomain = flowview_get_rdomain_from_domain($dst_domain);

	if ($post_nat_src_addr != '') {
		$post_nat_src_domain  = flowview_get_dns_from_ip($post_nat_src_addr, 100);
		$post_nat_src_rdomain = flowview_get_rdomain_from_domain($post_nat_src_domain);
	} else {
		$post_nat_src_domain  = '';
		$post_nat_src_rdomain = '';
	}

	if ($post_nat_dst_addr != '') {
		$post_nat_dst_domain  = flowview_get_dns_from_ip($post_nat_dst_addr, 100);
		$post_nat_dst_rdomain = flowview_get_rdomain_from_domain($post_nat_dst_domain);
	} else {
		$post_nat_dst_domain  = '';
		$post_nat_dst_rdomain = '';
	}

	if (isset($data[$flow_fields['src_port']])) {
		$src_rport = flowview_translate_port($data[$flow_fields['src_port']], false, false);
	} else {
		$src_rport = 0;
	}

	if (isset($data[$flow_fields['dst_port']])) {
		$dst_rport = flowview_translate_port($data[$flow_fields['dst_port']], false, false);
	} else {
		$dst_rport = 0;
	}

	if (isset($data[$flow_fields['dPkts']]) && $data[$flow_fields['dPkts']] > 0) {
		$pps = round($data[$flow_fields['dOctets']] / $data[$flow_fields['dPkts']], 3);
	} else {
		$pps = 0;
	}

	$sql = '(' .
		$listener_id                                        . ', ' .
		$fsid                                               . ', ' .
		check_set($data, $flow_fields['engine_type'])       . ', ' .
		check_set($data, $flow_fields['engine_id'])         . ', ' .
		check_set($data, $flow_fields['sampling_interval']) . ', ' .
		db_qstr($ex_addr)                                   . ', ' .
		$sysuptime                                          . ', ' .

		'INET6_ATON(' . db_qstr($src_addr) . ')'            . ', ' .
		db_qstr($src_domain)                                . ', ' .
		db_qstr($src_rdomain)                               . ', ' .
		flowview_geo_fill_as(check_set($data, $flow_fields['src_as']), $src_addr) . ', ' .
		check_set($data, $flow_fields['src_if'])            . ', ' .
		$src_prefix                                         . ', ' .
		check_set($data, $flow_fields['src_port'])          . ', ' .
		db_qstr($src_rport)                                 . ', ' .

		'INET6_ATON(' . db_qstr($dst_addr) . ')'            . ', ' .
		db_qstr($dst_domain)                                . ', ' .
		db_qstr($dst_rdomain)                               . ', ' .
		flowview_geo_fill_as(check_set($data, $flow_fields['dst_as']), $dst_addr) . ', ' .
		check_set($data, $flow_fields['dst_if'])            . ', ' .
		$dst_prefix                                         . ', ' .
		check_set($data, $flow_fields['dst_port'])          . ', ' .
		db_qstr($dst_rport)                                 . ', ' .

		db_qstr($nexthop)                                   . ', ' .
		check_set($data, $flow_fields['protocol'])          . ', ' .
		db_qstr($start_date)                                . ', ' .
		db_qstr($end_date)                                  . ', ' .

		$flows                                              . ', ' .
		check_set($data, $flow_fields['dPkts'])             . ', ' .
		check_set($data, $flow_fields['dOctets'])           . ', ' .
		$pps                                                . ', ' .
		check_set($data, $flow_fields['tos'])               . ', ' .
		check_set($data, $flow_fields['flags'])             .

		flowview_nat_value_segment(
			$post_nat_src_addr, $post_nat_src_domain, $post_nat_src_rdomain, check_set($data, $flow_fields['post_nat_src_port']),
			$post_nat_dst_addr, $post_nat_dst_domain, $post_nat_dst_rdomain, check_set($data, $flow_fields['post_nat_dst_port'])
		) .

		flowview_app_value_segment($app_id) . ')';

	if ($app_id > 0) {
		$end_ts = strtotime(substr($end_date, 0, 19));

		if ($end_ts !== false) {
			$flowview_app_hours[(int) (floor($end_ts / 3600) * 3600)] = true;
		}
	}

	return $sql;
}

/*
 * flowview_nat_value_segment - builds the trailing post-NAT VALUES fragment
 * (including its leading comma) for a raw-partition INSERT, or an empty
 * string when the current partition table has not been backfilled with the
 * NAT columns (see get_sql_prefix()/$flowview_nat_columns_active), so the
 * tuple's arity always matches the column list that INSERT is using.
 */
/**
 * @param mixed $src_addr
 * @param mixed $src_domain
 * @param mixed $src_rdomain
 * @param mixed $src_port
 * @param mixed $dst_addr
 * @param mixed $dst_domain
 * @param mixed $dst_rdomain
 * @param mixed $dst_port
 *
 * @return string
 */
function flowview_nat_value_segment($src_addr, $src_domain, $src_rdomain, $src_port, $dst_addr, $dst_domain, $dst_rdomain, $dst_port): string {
	global $flowview_nat_columns_active;

	if (empty($flowview_nat_columns_active)) {
		return '';
	}

	return ', ' .
		($src_addr != '' ? 'INET6_ATON(' . db_qstr($src_addr) . ')' : db_qstr('')) . ', ' .
		db_qstr($src_domain)  . ', ' .
		db_qstr($src_rdomain) . ', ' .
		$src_port             . ', ' .
		($dst_addr != '' ? 'INET6_ATON(' . db_qstr($dst_addr) . ')' : db_qstr('')) . ', ' .
		db_qstr($dst_domain)  . ', ' .
		db_qstr($dst_rdomain) . ', ' .
		$dst_port;
}

/**
 * @param mixed $data
 * @param mixed $index
 * @param bool $quote
 *
 * @return mixed
 */
function check_set(&$data, $index, bool $quote = false) {
	if (isset($data[$index])) {
		if ($quote) {
			return db_qstr($data[$index]);
		} else {
			return $data[$index];
		}
	} else {
		if ($quote) {
			return db_qstr('');
		} else {
			return 0;
		}
	}
}

/**
 * sig_handler - provides a generic means to catch exceptions to the Cacti log.
 *
 * @param mixed $signo
 *
 * @return void
 */
function sig_handler($signo): void {
	global $taskname, $force, $config, $reload, $flowview_sighup_settings;

	switch ($signo) {
		case SIGHUP:
			cacti_log('NOTE: Flow Collector request received to reload is running configuration.', false, 'FLOWVIEW');

			$reload = true;

			foreach($flowview_sighup_settings as $setting) {
				$rsetting = read_config_option($setting, true);
			}

			break;
		case SIGTERM:
		case SIGINT:
			cacti_log("WARNING: Flowview Listener $taskname is shutting down by signal!", false, 'FLOWVIEW');

			if (!$force) {
				unregister_process('flowview', $taskname, $config['poller_id'], (int) getmypid());
			}

			exit(1);
		default:
			/* ignore all other signals */
	}
}

/**
 * display_version - displays version information
 *
 * @return void
 */
function display_version(): void {
	$version = get_cacti_cli_version();
	print "Cacti Flow Capture Utility, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * display_help - displays help information
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print PHP_EOL . "usage: flow_collector.php --listener-id=ID [--debug]" . PHP_EOL . PHP_EOL;

	print "Cacti utility receiving flow data over a socket." . PHP_EOL . PHP_EOL;

	print "Options:" . PHP_EOL;
	print "    --listener-id=ID  The listener-id to collect for." . PHP_EOL;
	print "    --debug           Provide some debug output during collection." . PHP_EOL . PHP_EOL;
}

