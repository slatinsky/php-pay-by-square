<?php

/*
 * LZMA1 encoder for PAY by square specifications 1.2.0, section 3.11 (LC=3, LP=0, PB=2, 128 KiB dictionary).
 * Produces a raw stream (no .lzma or .xz header) ending with an end marker, the same format as
 * `xz --format=raw --lzma1=lc=3,lp=0,pb=2,dict=128KiB`, so the system xz is not needed.
 *
 * Matches are found greedily with hash chains. That is far from xz's optimal parsing, but PAY by square
 * data is a few hundred bytes, so the output is only a few percent larger than from xz.
 *
 * Needs 64-bit PHP: the range coder's low value has up to 33 bits.
 */

function lzma_compress($input)
{
	if (PHP_INT_SIZE < 8)
		throw new RuntimeException('LZMA encoder needs 64-bit PHP');
	$encoder = new LzmaEncoder($input);
	return $encoder->compress();
}

final class LzmaRangeEncoder
{
	private $bytes = '';
	private $low = 0; // up to 33 bits
	private $range = 0xFFFFFFFF;
	private $cache = 0;
	private $cacheSize = 1;

	public function bit(array &$probs, $index, $bit)
	{
		$prob = $probs[$index];
		$bound = ($this->range >> 11) * $prob;
		if ($bit === 0) {
			$this->range = $bound;
			$probs[$index] = $prob + ((2048 - $prob) >> 5);
		} else {
			$this->low += $bound;
			$this->range -= $bound;
			$probs[$index] = $prob - ($prob >> 5);
		}
		while ($this->range < 0x1000000) {
			$this->range <<= 8;
			$this->shiftLow();
		}
	}

	public function directBits($value, $count)
	{
		for ($i = $count - 1; $i >= 0; $i--) {
			$this->range >>= 1;
			if (($value >> $i) & 1)
				$this->low += $this->range;
			while ($this->range < 0x1000000) {
				$this->range <<= 8;
				$this->shiftLow();
			}
		}
	}

	public function tree(array &$probs, $offset, $numBits, $symbol)
	{
		$m = 1;
		for ($i = $numBits - 1; $i >= 0; $i--) {
			$bit = ($symbol >> $i) & 1;
			$this->bit($probs, $offset + $m, $bit);
			$m = ($m << 1) | $bit;
		}
	}

	public function reverseTree(array &$probs, $offset, $numBits, $symbol)
	{
		$m = 1;
		for ($i = 0; $i < $numBits; $i++) {
			$bit = ($symbol >> $i) & 1;
			$this->bit($probs, $offset + $m, $bit);
			$m = ($m << 1) | $bit;
		}
	}

	public function finish()
	{
		for ($i = 0; $i < 5; $i++)
			$this->shiftLow();
		return $this->bytes;
	}

	private function shiftLow()
	{
		$carry = $this->low >= 0x100000000 ? 1 : 0;
		if ($carry || $this->low < 0xFF000000) {
			$byte = $this->cache;
			do {
				$this->bytes .= chr(($byte + $carry) & 0xFF);
				$byte = 0xFF;
			} while (--$this->cacheSize !== 0);
			$this->cache = ($this->low >> 24) & 0xFF;
		}
		$this->cacheSize++;
		$this->low = ($this->low & 0xFFFFFF) << 8;
	}
}

final class LzmaLengthEncoder
{
	private $choice;
	private $low;
	private $mid;
	private $high;

	public function __construct()
	{
		$this->choice = array_fill(0, 2, 1024);
		$this->low = array_fill(0, 8 << LzmaEncoder::PB, 1024);
		$this->mid = array_fill(0, 8 << LzmaEncoder::PB, 1024);
		$this->high = array_fill(0, 256, 1024);
	}

	public function encode(LzmaRangeEncoder $rc, $length, $posState)
	{
		$symbol = $length - LzmaEncoder::MATCH_LEN_MIN;
		if ($symbol < 8) {
			$rc->bit($this->choice, 0, 0);
			$rc->tree($this->low, $posState << 3, 3, $symbol);
		} else if ($symbol < 16) {
			$rc->bit($this->choice, 0, 1);
			$rc->bit($this->choice, 1, 0);
			$rc->tree($this->mid, $posState << 3, 3, $symbol - 8);
		} else {
			$rc->bit($this->choice, 0, 1);
			$rc->bit($this->choice, 1, 1);
			$rc->tree($this->high, 0, 8, $symbol - 16);
		}
	}
}

final class LzmaEncoder
{
	const LC = 3;
	const PB = 2;
	const POS_MASK = 3; // (1 << PB) - 1
	const DICT_SIZE = 131072; // 1 << 17

	const NUM_STATES = 12;
	const MATCH_LEN_MIN = 2;
	const MATCH_LEN_MAX = 273;
	const END_POS_MODEL_INDEX = 14;
	const NUM_FULL_DISTANCES = 128; // 1 << (END_POS_MODEL_INDEX >> 1)
	const NUM_ALIGN_BITS = 4;
	const NUM_LEN_TO_POS_STATES = 4;
	const NUM_POS_SLOT_BITS = 6;

	const MAX_CHAIN = 256;

	private $data; // input bytes as integers
	private $size;
	private $rc;

	private $isMatch;
	private $isRep;
	private $isRepG0;
	private $isRep0Long;
	private $posSlots;
	private $specPos;
	private $align;
	private $literals;
	private $matchLengths;
	private $repLengths;

	// hash chains of positions with the same two leading bytes, newest first
	private $head = array();
	private $chain = array();
	private $inserted = 0;

	private $state = 0;
	private $rep0 = -1; // -1 until the first match, rep matches are not used before that
	private $pos = 0;

	public function __construct($input)
	{
		$this->data = $input === '' ? array() : array_values(unpack('C*', $input));
		$this->size = count($this->data);
		$this->rc = new LzmaRangeEncoder();
		$this->isMatch = array_fill(0, self::NUM_STATES << self::PB, 1024);
		$this->isRep = array_fill(0, self::NUM_STATES, 1024);
		$this->isRepG0 = array_fill(0, self::NUM_STATES, 1024);
		$this->isRep0Long = array_fill(0, self::NUM_STATES << self::PB, 1024);
		$this->posSlots = array_fill(0, self::NUM_LEN_TO_POS_STATES << self::NUM_POS_SLOT_BITS, 1024);
		$this->specPos = array_fill(0, self::NUM_FULL_DISTANCES - self::END_POS_MODEL_INDEX, 1024);
		$this->align = array_fill(0, 1 << self::NUM_ALIGN_BITS, 1024);
		$this->literals = array_fill(0, 0x300 << self::LC, 1024);
		$this->matchLengths = new LzmaLengthEncoder();
		$this->repLengths = new LzmaLengthEncoder();
	}

	public function compress()
	{
		while ($this->pos < $this->size) {
			$posState = $this->pos & self::POS_MASK;
			$maxLength = min(self::MATCH_LEN_MAX, $this->size - $this->pos);
			$this->insertUpTo($this->pos);
			list($length, $distance) = $this->longestMatch($maxLength);
			$repLength = $this->rep0 >= 0 ? $this->matchLength($this->rep0, $maxLength) : 0;

			if ($repLength >= self::MATCH_LEN_MIN && $repLength + 1 >= $length) {
				$this->rc->bit($this->isMatch, ($this->state << self::PB) + $posState, 1);
				$this->rc->bit($this->isRep, $this->state, 1);
				$this->rc->bit($this->isRepG0, $this->state, 0);
				$this->rc->bit($this->isRep0Long, ($this->state << self::PB) + $posState, 1);
				$this->repLengths->encode($this->rc, $repLength, $posState);
				$this->state = $this->state < 7 ? 8 : 11;
				$this->pos += $repLength;
			} else if ($length >= 3 || ($length === self::MATCH_LEN_MIN && $distance < 128)) {
				$this->encodeMatch($length, $distance, $posState);
				$this->rep0 = $distance;
				$this->pos += $length;
			} else if ($repLength === 1) {
				// "short rep": one byte repeated from rep0
				$this->rc->bit($this->isMatch, ($this->state << self::PB) + $posState, 1);
				$this->rc->bit($this->isRep, $this->state, 1);
				$this->rc->bit($this->isRepG0, $this->state, 0);
				$this->rc->bit($this->isRep0Long, ($this->state << self::PB) + $posState, 0);
				$this->state = $this->state < 7 ? 9 : 11;
				$this->pos += 1;
			} else {
				$this->encodeLiteral($posState);
				$this->pos += 1;
			}
		}

		// end marker: a match with the largest distance
		$this->encodeMatch(self::MATCH_LEN_MIN, 0xFFFFFFFF, $this->pos & self::POS_MASK);
		return $this->rc->finish();
	}

	private function insertUpTo($end)
	{
		for (; $this->inserted < $end; $this->inserted++) {
			if ($this->inserted + 1 >= $this->size)
				continue;
			$hash = $this->data[$this->inserted] | ($this->data[$this->inserted + 1] << 8);
			$this->chain[$this->inserted] = isset($this->head[$hash]) ? $this->head[$hash] : -1;
			$this->head[$hash] = $this->inserted;
		}
	}

	// distance is zero based (0 means the previous byte), as everywhere in LZMA
	private function matchLength($distance, $maxLength)
	{
		$start = $this->pos - $distance - 1;
		$length = 0;
		while ($length < $maxLength && $this->data[$start + $length] === $this->data[$this->pos + $length])
			$length++;
		return $length;
	}

	private function longestMatch($maxLength)
	{
		$bestLength = 0;
		$bestDistance = 0;
		if ($maxLength < self::MATCH_LEN_MIN)
			return array($bestLength, $bestDistance);
		$hash = $this->data[$this->pos] | ($this->data[$this->pos + 1] << 8);
		$candidate = isset($this->head[$hash]) ? $this->head[$hash] : -1;
		for ($tries = 0; $candidate >= 0 && $tries < self::MAX_CHAIN; $tries++) {
			$distance = $this->pos - $candidate - 1;
			if ($distance >= self::DICT_SIZE)
				break;
			$length = $this->matchLength($distance, $maxLength);
			if ($length > $bestLength) {
				$bestLength = $length;
				$bestDistance = $distance;
				if ($length === $maxLength)
					break;
			}
			$candidate = $this->chain[$candidate];
		}
		return array($bestLength, $bestDistance);
	}

	private static function posSlot($distance)
	{
		if ($distance < 4)
			return $distance;
		$highestBit = 0;
		for ($rest = $distance; $rest > 1; $rest >>= 1)
			$highestBit++;
		return ($highestBit << 1) | (($distance >> ($highestBit - 1)) & 1);
	}

	private function encodeMatch($length, $distance, $posState)
	{
		$this->rc->bit($this->isMatch, ($this->state << self::PB) + $posState, 1);
		$this->rc->bit($this->isRep, $this->state, 0);
		$this->matchLengths->encode($this->rc, $length, $posState);
		$slot = self::posSlot($distance);
		$lenToPosState = min($length - self::MATCH_LEN_MIN, self::NUM_LEN_TO_POS_STATES - 1);
		$this->rc->tree($this->posSlots, $lenToPosState << self::NUM_POS_SLOT_BITS, self::NUM_POS_SLOT_BITS, $slot);
		if ($slot >= 4) {
			$footerBits = ($slot >> 1) - 1;
			$base = (2 | ($slot & 1)) << $footerBits;
			$reduced = $distance - $base;
			if ($slot < self::END_POS_MODEL_INDEX) {
				$this->rc->reverseTree($this->specPos, $base - $slot - 1, $footerBits, $reduced);
			} else {
				$this->rc->directBits($reduced >> self::NUM_ALIGN_BITS, $footerBits - self::NUM_ALIGN_BITS);
				$this->rc->reverseTree($this->align, 0, self::NUM_ALIGN_BITS, $reduced & ((1 << self::NUM_ALIGN_BITS) - 1));
			}
		}
		$this->state = $this->state < 7 ? 7 : 10;
	}

	private function encodeLiteral($posState)
	{
		$this->rc->bit($this->isMatch, ($this->state << self::PB) + $posState, 0);
		$byte = $this->data[$this->pos];
		$offset = 0x300 * ($this->pos > 0 ? $this->data[$this->pos - 1] >> (8 - self::LC) : 0);
		if ($this->state < 7) {
			$this->rc->tree($this->literals, $offset, 8, $byte);
		} else {
			// after a match the decoder uses the byte at rep0 as extra context
			$matchByte = $this->data[$this->pos - $this->rep0 - 1];
			$context = 1;
			$same = true;
			for ($i = 7; $i >= 0; $i--) {
				$bit = ($byte >> $i) & 1;
				$index = $context;
				if ($same) {
					$matchBit = ($matchByte >> $i) & 1;
					$index += (1 + $matchBit) << 8;
					$same = $matchBit === $bit;
				}
				$this->rc->bit($this->literals, $offset + $index, $bit);
				$context = ($context << 1) | $bit;
			}
		}
		$this->state = $this->state < 4 ? 0 : ($this->state < 10 ? $this->state - 3 : $this->state - 6);
	}
}
