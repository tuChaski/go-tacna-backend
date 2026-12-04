import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from simular_micro import ApiError, position_at, route_distances


class SimularMicroTest(unittest.TestCase):
    def test_interpolates_and_reverses_without_teleporting(self):
        points = [[-70.25, -18.01], [-70.24, -18.01], [-70.23, -18.01]]
        distances = route_distances(points)
        total = distances[-1]

        self.assertEqual(position_at(points, distances, 0), (-18.01, -70.25))
        latitude, longitude = position_at(points, distances, total / 2)
        self.assertAlmostEqual(latitude, -18.01)
        self.assertAlmostEqual(longitude, -70.24, places=3)
        self.assertEqual(position_at(points, distances, total), (-18.01, -70.23))
        self.assertEqual(position_at(points, distances, 2 * total), (-18.01, -70.25))

    def test_rejects_invalid_geometry(self):
        with self.assertRaises(ApiError):
            route_distances([[-70.25, -18.01]])
        with self.assertRaises(ApiError):
            route_distances([[200, -18.01], [-70.24, -18.02]])
        with self.assertRaises(ApiError):
            route_distances([[-70.25, -18.01], [-70.25, -18.01]])


if __name__ == "__main__":
    unittest.main()
